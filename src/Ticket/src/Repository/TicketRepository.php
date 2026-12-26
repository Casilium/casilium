<?php

declare(strict_types=1);

namespace Ticket\Repository;

use Carbon\Carbon;
use Carbon\CarbonInterface;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityRepository;
use Doctrine\ORM\NonUniqueResultException;
use Doctrine\ORM\NoResultException;
use Doctrine\ORM\Query;
use Doctrine\ORM\QueryBuilder;
use Exception;
use Organisation\Entity\Organisation;
use ServiceLevel\Entity\SlaTarget;
use ServiceLevel\Service\CalculateBusinessHours;
use Ticket\Entity\Agent;
use Ticket\Entity\Status;
use Ticket\Entity\Ticket;
use Ticket\Entity\TicketResponse;
use Ticket\Service\TicketService;

use function array_keys;
use function array_map;
use function array_sum;
use function count;
use function intdiv;
use function intval;
use function is_array;
use function is_numeric;
use function max;
use function sort;

class TicketRepository extends EntityRepository implements TicketRepositoryInterface
{
    /** @var array<int, CalculateBusinessHours> */
    private array $businessHoursCalculators = [];

    /**
     * Find ticket by UUID
     *
     * @param string $uuid UUID of the ticket
     * @return Ticket|null Ticket or null if not found
     */
    public function findTicketByUuid(string $uuid): ?Ticket
    {
        return $this->getEntityManager()
            ->createQuery('SELECT t FROM Ticket\Entity\Ticket t WHERE t.uuid = ?1')
            ->setParameter(1, $uuid)
            ->getSingleResult();
    }

    /**
     * Save ticket
     *
     * @param Ticket $ticket Ticket to save
     * @return Ticket Saved ticket is returned
     */
    public function save(Ticket $ticket): Ticket
    {
        // todo: organisation refuses to persist
        $organisationId = $ticket->getOrganisation()->getId();
        $reference      = $this->getEntityManager()->getReference(Organisation::class, $organisationId);
        $ticket->setOrganisation($reference);

        // todo sla refuses to persist
        $slaTarget = $ticket->getSlaTarget();
        if ($slaTarget !== null) {
            $slaTargetId  = $ticket->getSlaTarget()->getId();
            $slaReference = $this->getEntityManager()->getReference(SlaTarget::class, $slaTargetId);
            $ticket->setSlaTarget($slaReference);
        }

        $this->getEntityManager()->persist($ticket);
        $this->getEntityManager()->flush();

        return $ticket;
    }

    /**
     * @param int $contactId Contact ID
     * @param int $limit number of recent tickets to fetch
     * @return array
     */
    public function findRecentTicketsByContact(int $contactId, $limit = 5): array
    {
        $sql   = 'SELECT t FROM Ticket\Entity\Ticket t where t.contact = ?1 ORDER BY t.id DESC';
        $query = $this->getEntityManager()
            ->createQuery($sql)
            ->setParameter(1, $contactId)
            ->setMaxResults($limit);

        return $query->getResult();
    }

    /**
     * Fetch all tickets from DB using Doctrine default signature.
     */
    public function findAll(): array
    {
        return $this->findAllTickets();
    }

    /**
     * Fetch all tickets from DB with filtering options.
     *
     * @param bool $fetchResolved Whether to include closed/resolved tickets
     * @return array ticket list
     */
    public function findAllTickets(bool $fetchResolved = true): array
    {
        $qb = $this->createQueryBuilder('q')
            ->select('t')
            ->from(Ticket::class, 't')
            ->orderBy('t.type', 'DESC')
            ->addOrderBy('t.status')
            ->addOrderBy('t.priority')
            ->addOrderBy('t.dueDate');

        if ($fetchResolved === false) {
            $qb->where('t.status < :status')
                ->setParameter('status', Ticket::STATUS_RESOLVED);
        }

        return $qb->getQuery()->getResult();
    }

    /**
     * Fetch tickets from database, paginated
     *
     * @param int $offset page offset
     * @param int $limit number of results to fetch
     * @param array $options array of options to pass
     * @return Query Query to pass to paginator
     */
    public function findTicketsByPagination(array $options = [], int $offset = 0, int $limit = 2): Query
    {
        $qb = $this->buildTicketPaginationQueryBuilder($options);

        return $qb->getQuery()
            ->setMaxResults($limit)
            ->setFirstResult($offset);
    }

    public function findTicketListSignatureData(array $options = [], int $offset = 0, int $limit = 25): array
    {
        $qb = $this->buildTicketPaginationQueryBuilder($options);
        $qb->select([
            't.id AS id',
            't.uuid AS uuid',
            't.shortDescription AS short_description',
            't.createdAt AS created_at',
            't.dueDate AS due_date',
            't.lastResponseDate AS last_response_date',
            'IDENTITY(t.status) AS status_id',
            'IDENTITY(t.priority) AS priority_id',
            'IDENTITY(t.queue) AS queue_id',
            'IDENTITY(t.organisation) AS organisation_id',
            'IDENTITY(t.contact) AS contact_id',
            'IDENTITY(t.site) AS site_id',
        ]);

        return $qb->getQuery()
            ->setMaxResults($limit)
            ->setFirstResult($offset)
            ->getArrayResult();
    }

    /**
     * Fetch tickets belonging to organisation
     *
     * @param string $uuid UUID of organisation
     * @return array of tickets by organisation
     */
    public function findByOrganisationUuid(string $uuid): array
    {
        $qb = $this->createQueryBuilder('q');

        $qb->select('t')
            ->from(Ticket::class, 't')
            ->where('o.uuid = :uuid')
            ->setParameter('uuid', $uuid)
            ->leftJoin('t.organisation', 'o')
            ->orderBy('t.status')
            ->addOrderBy('t.priority')
            ->addOrderBy('t.dueDate');

        return $qb->getQuery()->getResult();
    }

    private function buildTicketPaginationQueryBuilder(array $options): QueryBuilder
    {
        $qb = $this->getEntityManager()->createQueryBuilder();
        $qb->select('t')
            ->from(Ticket::class, 't');

        // apply sort order
        if (isset($options['order_by']) && $options['order_by'] === 'newest') {
            $qb->orderBy('t.id', 'DESC');
        } else {
            $qb->orderBy('t.type', 'DESC')
                ->addOrderBy('t.status')
                ->addOrderBy('t.priority')
                ->addOrderBy('t.dueDate');
        }

        // apply status filter: explicit status_id takes priority, otherwise use default
        if (isset($options['status_id'])) {
            if (is_array($options['status_id'])) {
                $statusIds = array_map('intval', $options['status_id']);
                $qb->andWhere('t.status IN (:statuses)')
                    ->setParameter('statuses', $statusIds);
            } else {
                $qb->andWhere('t.status = :status')
                    ->setParameter('status', (int) $options['status_id']);
            }
        } elseif (isset($options['hide_completed']) && $options['hide_completed'] === true) {
            $qb->andWhere('t.status <= :status')
                ->setParameter('status', Ticket::STATUS_ON_HOLD);
        } else {
            $qb->andWhere('t.status <= :status')
                ->setParameter('status', Ticket::STATUS_CLOSED);
        }

        // if list queue show tickets for queue
        if (isset($options['queue_id'])) {
            $queueId = (int) $options['queue_id'];
            $qb->andWhere('t.queue = :queue')
                ->setParameter('queue', $queueId);
        }

        // if organisation uuid is defined, grab that organisation only
        if (isset($options['organisation_uuid'])) {
            $organisationUuid = $options['organisation_uuid'];
            $qb->leftJoin('t.organisation', 'o')
                ->andWhere('o.uuid = :uuid')
                ->setParameter('uuid', $organisationUuid);
        }

        // if filtering by overdue tickets
        if (isset($options['overdue']) && $options['overdue'] === true) {
            $now = Carbon::now('UTC');
            $qb->andWhere('t.dueDate < :now')
                ->andWhere('t.status < :resolvedStatus')
                ->setParameter('now', $now->toDateTime(), Types::DATETIME_MUTABLE)
                ->setParameter('resolvedStatus', Ticket::STATUS_RESOLVED);
        }

        // if filtering by due today tickets
        if (isset($options['due_today']) && $options['due_today'] === true) {
            $today = Carbon::now('UTC');
            $qb->andWhere('t.dueDate BETWEEN :dateMin AND :dateMax')
                ->andWhere('t.status < :resolvedStatus')
                ->setParameter('dateMin', $today->copy()->startOfDay()->toDateTime(), Types::DATETIME_MUTABLE)
                ->setParameter('dateMax', $today->copy()->endOfDay()->toDateTime(), Types::DATETIME_MUTABLE)
                ->setParameter('resolvedStatus', Ticket::STATUS_RESOLVED);
        }

        // if filtering by unresolved tickets (New + In Progress)
        if (isset($options['unresolved']) && $options['unresolved'] === true) {
            $qb->andWhere('t.status IN (:unresolvedStatuses)')
                ->setParameter('unresolvedStatuses', [
                    Ticket::STATUS_NEW,
                    Ticket::STATUS_IN_PROGRESS,
                ]);
        }

        // text search: match ticket ID (if numeric) or LIKE on descriptions
        if (! empty($options['search_text'])) {
            $searchText = $options['search_text'];
            if (is_numeric($searchText)) {
                $qb->andWhere(
                    't.id = :searchId OR t.shortDescription LIKE :searchText'
                    . ' OR t.longDescription LIKE :searchText'
                )->setParameter('searchId', (int) $searchText)
                    ->setParameter('searchText', '%' . $searchText . '%');
            } else {
                $qb->andWhere('t.shortDescription LIKE :searchText OR t.longDescription LIKE :searchText')
                    ->setParameter('searchText', '%' . $searchText . '%');
            }
        }

        // filter by contact
        if (isset($options['contact_id'])) {
            $qb->andWhere('t.contact = :contactId')
                ->setParameter('contactId', (int) $options['contact_id']);
        }

        // filter by created date range
        if (! empty($options['date_from'])) {
            $qb->andWhere('t.createdAt >= :dateFrom')
                ->setParameter('dateFrom', $options['date_from'] . ' 00:00:00');
        }

        if (! empty($options['date_to'])) {
            $qb->andWhere('t.createdAt <= :dateTo')
                ->setParameter('dateTo', $options['date_to'] . ' 23:59:59');
        }

        return $qb;
    }

    /**
     * Find unresolved ticket count
     *
     * @return int unresolved count
     * @throws NoResultException
     * @throws NonUniqueResultException
     */
    public function findUnresolvedTicketCount(): int
    {
        return (int) $this->createQueryBuilder('t')
            ->select('COUNT(t.id)')
            ->where('t.status IN (:ids)')
            ->setParameter('ids', [
                Ticket::STATUS_NEW,
                Ticket::STATUS_IN_PROGRESS,
            ])
            ->getQuery()
            ->useQueryCache(true)
            ->getSingleScalarResult();
    }

    public function findDueTodayTicketCount(): int
    {
        $today = Carbon::now('UTC');

        return (int) $this->createQueryBuilder('t')
            ->select('COUNT(t.id)')
            ->where('t.dueDate BETWEEN :dateMin AND :dateMax')
            ->setParameter('dateMin', $today->copy()->startOfDay()->toDateTime(), Types::DATETIME_MUTABLE)
            ->setParameter('dateMax', $today->copy()->endOfDay()->toDateTime(), Types::DATETIME_MUTABLE)
            ->andWhere('t.status < :status')
            ->setParameter('status', Ticket::STATUS_RESOLVED)
            ->getQuery()
            ->useQueryCache(true)
            ->getSingleScalarResult();
    }

    public function findOverdueTicketCount(): int
    {
        $today = Carbon::now('UTC');

        return (int) $this->createQueryBuilder('t')
            ->select('COUNT(t.id)')
            ->where('t.dueDate < :date')
            ->setParameter('date', $today->toDateTime(), Types::DATETIME_MUTABLE)
            ->andWhere('t.status < :status')
            ->setParameter('status', Ticket::STATUS_RESOLVED)
            ->getQuery()
            ->useQueryCache(true)
            ->getSingleScalarResult();
    }

    public function findOpenTicketCount(): int
    {
        return (int) $this->createQueryBuilder('t')
            ->select('COUNT(t.id)')
            ->where('t.status = :status')
            ->setParameter('status', Ticket::STATUS_NEW)
            ->getQuery()
            ->useQueryCache(true)
            ->getSingleScalarResult();
    }

    public function findOnHoldTicketCount(): int
    {
        return (int) $this->createQueryBuilder('t')
            ->select('COUNT(t.id)')
            ->where('t.status = :status')
            ->setParameter('status', Ticket::STATUS_ON_HOLD)
            ->getQuery()
            ->useQueryCache(true)
            ->getSingleScalarResult();
    }

    /**
     * Find total ticket count, to find between a period pass options as array.
     * Example: ['start' => '2020-01-01', 'end' => 2020-01-31']
     *
     * @param array $options optional start/end, defaults to all time
     * @return int number of tickets
     * @throws NoResultException
     * @throws NonUniqueResultException
     */
    public function findTotalTicketCount(array $options = []): int
    {
        $start        = isset($options['start']) ? Carbon::parse($options['start'], 'UTC') : null;
        $end          = isset($options['end']) ? Carbon::parse($options['end'], 'UTC') : null;
        $organisation = isset($options['organisation']) ? intval($options['organisation']) : null;

        $qb = $this->createQueryBuilder('t')
            ->select('COUNT(t.id)');

        if ($start !== null && $end !== null) {
            $qb->andWhere('t.createdAt BETWEEN :dateMin AND :dateMax')
                ->setParameter('dateMin', $start->copy()->startOfDay()->toDateTime(), Types::DATETIME_MUTABLE)
                ->setParameter('dateMax', $end->copy()->endOfDay()->toDateTime(), Types::DATETIME_MUTABLE);
        }

        if (null !== $organisation) {
            $qb->andWhere('t.organisation = :organisation')
                ->setParameter('organisation', $organisation);
        }

        return (int) $qb->getQuery()
            ->getSingleScalarResult();
    }

    public function findTicketCount(array $options = []): int
    {
        $start        = isset($options['start']) ? Carbon::parse($options['start'], 'UTC') : null;
        $end          = isset($options['end']) ? Carbon::parse($options['end'], 'UTC') : null;
        $organisation = isset($options['organisation']) ? intval($options['organisation']) : null;
        $status       = isset($options['status']) ? intval($options['status']) : null;
        $type         = isset($options['type']) ? intval($options['type']) : null;

        $qb = $this->createQueryBuilder('t')
            ->select('COUNT(t.id)');

        if ($start !== null && $end !== null) {
            $qb->andWhere('t.createdAt BETWEEN :dateMin AND :dateMax')
                ->setParameter('dateMin', $start->copy()->startOfDay()->toDateTime(), Types::DATETIME_MUTABLE)
                ->setParameter('dateMax', $end->copy()->endOfDay()->toDateTime(), Types::DATETIME_MUTABLE);
        }

        if (null !== $organisation) {
            $qb->andWhere('t.organisation = :organisation')
                ->setParameter('organisation', $organisation);
        }

        if (null !== $status) {
            $qb->andWhere('t.status = :status')
                ->setParameter('status', $status);
        }

        if (null !== $type) {
            $qb->andWhere('t.type = :type')
                ->setParameter('type', $type);
        }

        return (int) $qb->getQuery()
            ->getSingleScalarResult();
    }

    public function findResolvedTicketCount(): int
    {
        return (int) $this->createQueryBuilder('t')
            ->select('COUNT(t.id)')
            ->where('t.status = :status')
            ->setParameter('status', [Ticket::STATUS_RESOLVED])
            ->getQuery()
            ->useQueryCache(true)
            ->getSingleScalarResult();
    }

    public function findClosedTicketCount(): int
    {
        return (int) $this->createQueryBuilder('t')
            ->select('COUNT(t.id)')
            ->where('t.status = :status')
            ->setParameter('status', [Ticket::STATUS_CLOSED])
            ->getQuery()
            ->useQueryCache(true)
            ->getSingleScalarResult();
    }

    public function closeResolvedTickets(int $days = 2): int
    {
        // get current date
        $today = Carbon::now('UTC');
        $today = $today->subDays($days);

        $sql  = 'UPDATE Ticket\Entity\Ticket t ';
        $sql .= 'SET t.status = 5,t.closeDate = :closed WHERE t.status = 4 AND t.resolveDate < :dateMin';
        return $this->getEntityManager()
            ->createQuery($sql)
            ->setParameter('closed', Carbon::now('UTC')->toDateTime(), Types::DATETIME_MUTABLE)
            ->setParameter('dateMin', $today)
            ->execute();
    }

    public function findTicketsDueWithin(int $target, int $period): array
    {
        $date     = Carbon::now('UTC');
        $inFuture = clone $date;

        switch ($period) {
            case TicketService::DUE_PERIOD_MINUTES:
                $inFuture->addMinutes($target);
                break;
            case TicketService::DUE_PERIOD_HOURS:
                $inFuture->addHours($target);
                break;
            case TicketService::DUE_PERIOD_DAYS:
                $inFuture->addDays($target);
                break;
            case TicketService::DUE_PERIOD_WEEKS:
                $inFuture->addWeeks($target);
                break;
            case TicketService::DUE_PERIOD_MONTHS:
                $inFuture->addMonths($target);
                break;
        }

        $qb = $this->createQueryBuilder('q')
            ->select('t')
            ->from(Ticket::class, 't')
            ->andWhere('t.dueDate BETWEEN :dateMin AND :dateMax')
            ->setParameter('dateMin', $date->toDateTime(), Types::DATETIME_MUTABLE)
            ->setParameter('dateMax', $inFuture->toDateTime(), Types::DATETIME_MUTABLE)
            ->andWhere('t.status <= 2');

        return $qb->getQuery()->getResult();
    }

    public function findOverdueTickets(): array
    {
        $now = Carbon::now('UTC');

        return $this->getEntityManager()->createQueryBuilder('q')
            ->select('t')
            ->from(Ticket::class, 't')
            ->andWhere('t.dueDate < :today')
            ->andWhere('t.lastNotified < t.dueDate')
            ->setParameter('today', $now->toDateTime(), Types::DATETIME_MUTABLE)
            ->andWhere('t.status <= 3')
            ->getQuery()
            ->getResult();
    }

    public function findOverdueTicketsForDigest(): array
    {
        $now = Carbon::now('UTC');

        return $this->getEntityManager()->createQueryBuilder('q')
            ->select('t')
            ->from(Ticket::class, 't')
            ->andWhere('t.dueDate < :today')
            ->setParameter('today', $now->toDateTime(), Types::DATETIME_MUTABLE)
            ->andWhere('t.status <= 3')
            ->getQuery()
            ->getResult();
    }

    public function findWaitingTicketsToUpdateById(): array
    {
        $now = Carbon::now('UTC');

        $result = $this->getEntityManager()->createQueryBuilder('q')
            ->select('t.id')
            ->from(Ticket::class, 't')
            ->where('t.status = :t_status')
            ->andWhere('t.waitingResetDate < :date_now OR t.waitingResetDate is null')
            ->setParameter('date_now', $now->toDateTime(), Types::DATETIME_MUTABLE)
            ->andWhere('t.status = :t_status')
            ->setParameter('t_status', Status::STATUS_ON_HOLD)
            ->getQuery()
            ->getScalarResult();

        // as we only have one element per array we can use 'current' as a callback instead of a closure
        return array_map('current', $result);
    }

    public function findAgentStats(
        int $agentId,
        ?CarbonInterface $periodStart = null,
        ?CarbonInterface $periodEnd = null
    ): array {
        $agent = $this->getEntityManager()->getRepository(Agent::class)->find($agentId);
        if ($agent === null) {
            throw new Exception('Agent not found');
        }

        $stats = [];

        $qb = $this->getEntityManager()->createQueryBuilder()
            ->select('COUNT(t.id)')
            ->from(Ticket::class, 't')
            ->where('t.agent = :agent')
            ->setParameter('agent', $agentId);

        if ($periodStart && $periodEnd !== null) {
            $qb->andWhere('t.createdAt BETWEEN :dateMin AND :dateMax')
                ->setParameter('dateMin', $periodStart->toDateTime(), Types::DATETIME_MUTABLE)
                ->setParameter('dateMax', $periodEnd->toDateTime(), Types::DATETIME_MUTABLE);
        }

        $stats['raised'] = (int) $qb->getQuery()->getSingleScalarResult();

        /** @var Status[] $statusTypes */
        $statusTypes = $this->getEntityManager()->getRepository(Status::class)->findAll();

        foreach ($statusTypes as $statusType) {
            if ($statusType->getId() === Status::STATUS_OPEN) {
                continue;
            }

            $qb = $this->getEntityManager()->createQueryBuilder()
                ->select('COUNT(DISTINCT t.ticket)')
                ->from(TicketResponse::class, 't')
                ->where('t.agent = :agent')
                ->andWhere('t.ticketStatus = :status')
                ->setParameter('agent', $agentId)
                ->setParameter('status', $statusType->getId());

            if ($periodStart && $periodEnd !== null) {
                $qb->andWhere('t.responseDate BETWEEN :dateMin AND :dateMax')
                    ->setParameter('dateMin', $periodStart->toDateTime(), Types::DATETIME_MUTABLE)
                    ->setParameter('dateMax', $periodEnd->toDateTime(), Types::DATETIME_MUTABLE);
            }

            $stats[Status::getStatusTextFromId($statusType->getId())] = $qb->getQuery()->getSingleScalarResult();
        }

        return $stats;
    }

    public function findAllAgentStats(
        ?CarbonInterface $periodStart = null,
        ?CarbonInterface $periodEnd = null
    ): array {
        /** @var Agent[] $agents */
        $agents = $this->getEntityManager()->getRepository(Agent::class)->findBy([
            'status' => 1,
        ]);

        $stats = [];
        foreach ($agents as $agent) {
            $stats[$agent->getId()]         = $this->findAgentStats($agent->getId(), $periodStart, $periodEnd);
            $stats[$agent->getId()]['name'] = $agent->getFullName();
        }

        return $stats;
    }

    public function findUnresolvedTicketsByOrganisationAndPeriod(
        int $organisationId,
        CarbonInterface $periodStart,
        CarbonInterface $periodEnd,
        int $limit
    ): array {
        $qb = $this->createQueryBuilder('t')
            ->where('t.organisation = :organisation')
            ->andWhere('t.status IN (:statuses)')
            ->andWhere('t.createdAt BETWEEN :start AND :end')
            ->setParameter('organisation', $organisationId)
            ->setParameter('statuses', [
                Ticket::STATUS_NEW,
                Ticket::STATUS_IN_PROGRESS,
                Ticket::STATUS_ON_HOLD,
            ])
            ->setParameter('start', $periodStart->copy()->startOfDay()->toDateTime(), Types::DATETIME_MUTABLE)
            ->setParameter('end', $periodEnd->copy()->endOfDay()->toDateTime(), Types::DATETIME_MUTABLE)
            ->orderBy('t.dueDate', 'ASC');

        return $qb->getQuery()
            ->setMaxResults($limit)
            ->getResult();
    }

    private function createResolvedTicketQueryBuilder(
        ?CarbonInterface $periodStart,
        ?CarbonInterface $periodEnd,
        ?bool $requiresSla
    ): QueryBuilder {
        $qb = $this->createQueryBuilder('t')
            ->where('t.status IN (:statuses)')
            ->andWhere('t.resolveDate IS NOT NULL')
            ->setParameter('statuses', [Ticket::STATUS_RESOLVED, Ticket::STATUS_CLOSED]);

        if ($periodStart && $periodEnd) {
            $qb->andWhere('t.resolveDate BETWEEN :start AND :end')
                ->setParameter('start', $periodStart->toDateTime(), Types::DATETIME_MUTABLE)
                ->setParameter('end', $periodEnd->toDateTime(), Types::DATETIME_MUTABLE);
        }

        if ($requiresSla === true) {
            $qb->andWhere('t.slaTarget IS NOT NULL');
        } elseif ($requiresSla === false) {
            $qb->andWhere('t.slaTarget IS NULL');
        }

        return $qb;
    }

    /**
     * Find average resolution time in hours for resolved tickets
     *
     * @param CarbonInterface|null $periodStart Start of period
     * @param CarbonInterface|null $periodEnd End of period
     * @return float Average resolution time in hours
     */
    public function findAverageResolutionTime(
        ?CarbonInterface $periodStart = null,
        ?CarbonInterface $periodEnd = null
    ): float {
        return self::mean($this->resolutionHours($periodStart, $periodEnd, true));
    }

    public function findAverageResolutionTimeWithoutSla(
        ?CarbonInterface $periodStart = null,
        ?CarbonInterface $periodEnd = null
    ): float {
        return self::mean($this->resolutionHours($periodStart, $periodEnd, false));
    }

    /**
     * Mean hours between a ticket being raised and resolved.
     *
     * @param bool $requiresSla true counts tickets carrying an SLA target, false those without
     */
    /**
     * Mean and median working hours taken to resolve tickets in the period.
     *
     * The mean on its own is misleading here: one ticket left open for months
     * and cleared out drags a month of same-day work into the hundreds, so the
     * median is reported beside it.
     *
     * @param bool $requiresSla true counts tickets carrying an SLA target, false those without
     * @return array{mean: float, median: float, count: int}
     */
    public function findResolutionStats(
        ?CarbonInterface $periodStart = null,
        ?CarbonInterface $periodEnd = null,
        bool $requiresSla = true
    ): array {
        $hours = $this->resolutionHours($periodStart, $periodEnd, $requiresSla);

        return [
            'mean'   => self::mean($hours),
            'median' => self::median($hours),
            'count'  => count($hours),
        ];
    }

    /**
     * Mean and median working hours before an agent first replied.
     *
     * Taken from the responses themselves rather than ticket.first_response_date,
     * because that column is set by the first response of any kind. A customer
     * chasing before anyone had answered would count as a reply, which flatters
     * the figure.
     *
     * @param bool $requiresSla true counts tickets carrying an SLA target, false those without
     * @return array{mean: float, median: float, count: int}
     */
    public function findFirstResponseStats(
        ?CarbonInterface $periodStart = null,
        ?CarbonInterface $periodEnd = null,
        bool $requiresSla = true
    ): array {
        $hours = $this->firstResponseHours($periodStart, $periodEnd, $requiresSla);

        return [
            'mean'   => self::mean($hours),
            'median' => self::median($hours),
            'count'  => count($hours),
        ];
    }

    /**
     * Working hours between each ticket being raised and its first agent reply.
     *
     * A ticket counts when that first reply falls inside the period, so one
     * answered last month does not reappear because it was touched again.
     *
     * @return list<float>
     */
    private function firstResponseHours(
        ?CarbonInterface $periodStart,
        ?CarbonInterface $periodEnd,
        bool $requiresSla
    ): array {
        $qb = $this->getEntityManager()->createQueryBuilder()
            ->select('IDENTITY(r.ticket) AS ticketId', 'MIN(r.responseDate) AS firstResponse')
            ->from(TicketResponse::class, 'r')
            ->where('r.agent IS NOT NULL')
            ->groupBy('r.ticket');

        if ($periodStart && $periodEnd) {
            // bound as dates rather than formatted strings, so the platform
            // renders them and the comparison is not left to the database
            $qb->having('MIN(r.responseDate) BETWEEN :start AND :end')
                ->setParameter('start', $periodStart->toDateTime(), Types::DATETIME_MUTABLE)
                ->setParameter('end', $periodEnd->toDateTime(), Types::DATETIME_MUTABLE);
        }

        $firstReplies = [];
        foreach ($qb->getQuery()->getArrayResult() as $row) {
            $firstReplies[(int) $row['ticketId']] = $row['firstResponse'];
        }

        if ($firstReplies === []) {
            return [];
        }

        $tickets = $this->createQueryBuilder('t')
            ->where('t.id IN (:ids)')
            ->setParameter('ids', array_keys($firstReplies));

        if ($requiresSla) {
            $tickets->andWhere('t.slaTarget IS NOT NULL');
        } else {
            $tickets->andWhere('t.slaTarget IS NULL');
        }

        $hours = [];

        /** @var Ticket $ticket */
        foreach ($tickets->getQuery()->getResult() as $ticket) {
            $createdAt = Carbon::instance($ticket->getCreatedAt());
            $replied   = Carbon::parse($firstReplies[$ticket->getId()], 'UTC');

            $calculator = $this->businessHoursFor($ticket);
            $minutes    = $calculator === null
                ? (int) $createdAt->diffInMinutes($replied, absolute: true)
                : $calculator->diffInBusinessMinutes($createdAt, $replied);

            $hours[] = $minutes / 60;
        }

        return $hours;
    }

    /**
     * Working hours between raising and resolving each ticket in the period.
     *
     * Measured against the organisation's business hours, because that is what
     * every SLA target on the same screen is measured against. Organisations
     * with no SLA have no working window, so those fall back to elapsed time.
     *
     * @return list<float>
     */
    private function resolutionHours(
        ?CarbonInterface $periodStart,
        ?CarbonInterface $periodEnd,
        bool $requiresSla
    ): array {
        /** @var Ticket[] $tickets */
        $tickets = $this->createResolvedTicketQueryBuilder($periodStart, $periodEnd, $requiresSla)
            ->getQuery()
            ->getResult();

        $hours = [];

        foreach ($tickets as $ticket) {
            $resolveDate = $ticket->getResolveDate();
            if (null === $resolveDate) {
                continue;
            }

            $createdAt = Carbon::instance($ticket->getCreatedAt());
            $resolved  = Carbon::instance($resolveDate);

            $calculator = $this->businessHoursFor($ticket);
            $minutes    = $calculator === null
                ? (int) $createdAt->diffInMinutes($resolved, absolute: true)
                : $calculator->diffInBusinessMinutes($createdAt, $resolved);

            // time on hold is time the desk did not have the ticket
            $hours[] = max(0, $minutes - $ticket->getHeldMinutes()) / 60;
        }

        return $hours;
    }

    /**
     * Business hours for a ticket's organisation, or null when it has no SLA
     * and so no defined working window.
     *
     * Calculators are kept because one dashboard load walks every ticket
     * resolved in the period, and most share a handful of business hours.
     */
    private function businessHoursFor(Ticket $ticket): ?CalculateBusinessHours
    {
        $sla = $ticket->getOrganisation()->getSla();
        if ($sla === null) {
            return null;
        }

        $businessHours = $sla->getBusinessHours();

        return $this->businessHoursCalculators[$businessHours->getId() ?? 0]
            ??= new CalculateBusinessHours($businessHours);
    }

    /** @param list<float> $values */
    private static function mean(array $values): float
    {
        if ($values === []) {
            return 0.0;
        }

        return array_sum($values) / count($values);
    }

    /** @param list<float> $values */
    private static function median(array $values): float
    {
        if ($values === []) {
            return 0.0;
        }

        sort($values);
        $middle = intdiv(count($values), 2);

        return count($values) % 2 === 1
            ? $values[$middle]
            : ($values[$middle - 1] + $values[$middle]) / 2;
    }

    public function findResolvedTicketCountBySlaStatus(
        bool $hasSla,
        ?CarbonInterface $periodStart = null,
        ?CarbonInterface $periodEnd = null
    ): int {
        $qb = $this->createResolvedTicketQueryBuilder($periodStart, $periodEnd, $hasSla)
            ->select('COUNT(t.id)');

        return (int) $qb->getQuery()->getSingleScalarResult();
    }

    /**
     * Find SLA compliance stats for resolved tickets
     *
     * @param CarbonInterface|null $periodStart Start of period
     * @param CarbonInterface|null $periodEnd End of period
     * @param int|null $organisationId Organisation ID to filter
     * @param int|null $type Ticket type ID to filter
     * @return array{total:int,within:int}
     */
    public function findSlaComplianceStats(
        ?CarbonInterface $periodStart = null,
        ?CarbonInterface $periodEnd = null,
        ?int $organisationId = null,
        ?int $type = null
    ): array {
        $qb = $this->createQueryBuilder('t')
            ->where('t.status IN (:statuses)')
            ->andWhere('t.dueDate IS NOT NULL')
            ->andWhere('t.resolveDate IS NOT NULL')
            ->andWhere('t.slaTarget IS NOT NULL')
            ->setParameter('statuses', [Ticket::STATUS_RESOLVED, Ticket::STATUS_CLOSED]);

        if ($periodStart && $periodEnd) {
            $qb->andWhere('t.resolveDate BETWEEN :start AND :end')
                ->setParameter('start', $periodStart->toDateTime(), Types::DATETIME_MUTABLE)
                ->setParameter('end', $periodEnd->toDateTime(), Types::DATETIME_MUTABLE);
        }

        if (null !== $organisationId) {
            $qb->andWhere('t.organisation = :organisation')
                ->setParameter('organisation', $organisationId);
        }

        if (null !== $type) {
            $qb->andWhere('t.type = :type')
                ->setParameter('type', $type);
        }

        /** @var Ticket[] $tickets */
        $tickets = $qb->getQuery()->getResult();

        $measured  = 0;
        $withinSla = 0;

        foreach ($tickets as $ticket) {
            $resolveDate = $ticket->getResolveDate();
            $dueDate     = $ticket->getDueDate();

            if (null === $resolveDate || null === $dueDate) {
                continue;
            }

            $measured++;

            if ($resolveDate <= $dueDate) {
                $withinSla++;
            }
        }

        return [
            'total'  => $measured,
            'within' => $withinSla,
        ];
    }

    /**
     * Find SLA compliance rate as a percentage
     *
     * @param CarbonInterface|null $periodStart Start of period
     * @param CarbonInterface|null $periodEnd End of period
     * @param int|null $organisationId Organisation ID to filter
     * @param int|null $type Ticket type ID to filter
     * @return float SLA compliance rate (0-100)
     */
    public function findSlaComplianceRate(
        ?CarbonInterface $periodStart = null,
        ?CarbonInterface $periodEnd = null,
        ?int $organisationId = null,
        ?int $type = null
    ): float {
        $stats = $this->findSlaComplianceStats($periodStart, $periodEnd, $organisationId, $type);

        if ($stats['total'] === 0) {
            return 0.0;
        }

        return ($stats['within'] / $stats['total']) * 100;
    }

    /**
     * Search tickets by ID or short description
     *
     * @param string $query Search query (ticket ID or description fragment)
     * @param int $limit Maximum number of results
     * @return array Array of ticket search results
     */
    public function searchTickets(string $query, int $limit = 10): array
    {
        $qb = $this->getEntityManager()->createQueryBuilder()
            ->select(
                't.id',
                't.uuid',
                't.shortDescription',
                's.description AS statusDescription',
                'o.name AS organisationName',
                'CONCAT(c.firstName, \' \', c.lastName) AS contactName',
                't.createdAt'
            )
            ->from(Ticket::class, 't')
            ->leftJoin('t.status', 's')
            ->leftJoin('t.organisation', 'o')
            ->leftJoin('t.contact', 'c')
            ->orderBy('t.id', 'DESC')
            ->setMaxResults($limit);

        if (is_numeric($query)) {
            $qb->andWhere('t.id = :id OR t.shortDescription LIKE :query OR t.longDescription LIKE :query')
                ->setParameter('id', (int) $query)
                ->setParameter('query', '%' . $query . '%');
        } else {
            $qb->andWhere('t.shortDescription LIKE :query OR t.longDescription LIKE :query')
                ->setParameter('query', '%' . $query . '%');
        }

        return $qb->getQuery()->getArrayResult();
    }
}
