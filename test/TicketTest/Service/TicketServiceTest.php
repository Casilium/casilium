<?php

declare(strict_types=1);

namespace TicketTest\Service;

use Carbon\Carbon;
use DateTimeInterface;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\EntityRepository;
use Laminas\EventManager\EventManagerInterface;
use MailService\Service\MailService;
use Organisation\Entity\Organisation;
use Organisation\Service\OrganisationManager;
use OrganisationContact\Entity\Contact;
use OrganisationContact\Service\ContactService;
use OrganisationSite\Entity\SiteEntity;
use OrganisationSite\Service\SiteManager;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Prophecy\Argument;
use Prophecy\PhpUnit\ProphecyTrait;
use Prophecy\Prophecy\ObjectProphecy;
use ReflectionMethod;
use Ticket\Entity\Agent;
use Ticket\Entity\Priority;
use Ticket\Entity\Queue;
use Ticket\Entity\Status;
use Ticket\Entity\Ticket;
use Ticket\Entity\TicketResponse;
use Ticket\Entity\Type;
use Ticket\Repository\TicketRepository;
use Ticket\Service\QueueManager;
use Ticket\Service\TicketService;
use User\Entity\User;
use User\Service\UserManager;

use function str_contains;

class TicketServiceTest extends TestCase
{
    use ProphecyTrait;

    private TicketService $ticketService;
    private ObjectProphecy $eventManager;
    private ObjectProphecy $entityManager;
    private ObjectProphecy $organisationManager;
    private ObjectProphecy $siteManager;
    private ObjectProphecy $contactService;
    private ObjectProphecy $queueManager;
    private ObjectProphecy $userManager;
    private ObjectProphecy $mailService;

    protected function setUp(): void
    {
        $this->eventManager        = $this->prophesize(EventManagerInterface::class);
        $this->entityManager       = $this->prophesize(EntityManager::class);
        $this->organisationManager = $this->prophesize(OrganisationManager::class);
        $this->siteManager         = $this->prophesize(SiteManager::class);
        $this->contactService      = $this->prophesize(ContactService::class);
        $this->queueManager        = $this->prophesize(QueueManager::class);
        $this->userManager         = $this->prophesize(UserManager::class);
        $this->mailService         = $this->prophesize(MailService::class);

        $this->ticketService = new TicketService(
            $this->eventManager->reveal(),
            $this->entityManager->reveal(),
            $this->organisationManager->reveal(),
            $this->siteManager->reveal(),
            $this->contactService->reveal(),
            $this->queueManager->reveal(),
            $this->userManager->reveal(),
            $this->mailService->reveal()
        );
    }

    public function testGetOrganisationByUuid(): void
    {
        $uuid         = 'test-org-uuid';
        $organisation = $this->createMock(Organisation::class);

        $this->organisationManager->findOrganisationByUuid($uuid)
            ->willReturn($organisation);

        $result = $this->ticketService->getOrganisationByUuid($uuid);

        $this->assertSame($organisation, $result);
    }

    public function testGetOrganisationById(): void
    {
        $id           = 123;
        $organisation = $this->createMock(Organisation::class);

        $this->organisationManager->findOrganisationById($id)
            ->willReturn($organisation);

        $result = $this->ticketService->getOrganisationById($id);

        $this->assertSame($organisation, $result);
    }

    public function testFindSiteById(): void
    {
        $id   = 456;
        $site = $this->createMock(SiteEntity::class);

        $this->siteManager->fetchSiteById($id)
            ->willReturn($site);

        $result = $this->ticketService->findSiteById($id);

        $this->assertSame($site, $result);
    }

    public function testGetSitesByOrganisationId(): void
    {
        $id    = 789;
        $sites = [$this->createMock(SiteEntity::class)];

        $this->siteManager->fetchSitesByOrganisationId($id)
            ->willReturn($sites);

        $result = $this->ticketService->getSitesByOrganisationId($id);

        $this->assertSame($sites, $result);
    }

    public function testGetContactsByOrganisationId(): void
    {
        $id       = 101;
        $contacts = [$this->createMock(Contact::class)];

        $this->contactService->fetchContactsByOrganisationId($id, true)
            ->willReturn($contacts);

        $result = $this->ticketService->getContactsByOrganisationId($id);

        $this->assertSame($contacts, $result);
    }

    public function testFindContactById(): void
    {
        $id      = 202;
        $contact = $this->createMock(Contact::class);

        $this->contactService->findContactById($id)
            ->willReturn($contact);

        $result = $this->ticketService->findContactById($id);

        $this->assertSame($contact, $result);
    }

    public function testFindQueueById(): void
    {
        $id    = 303;
        $queue = $this->createMock(Queue::class);

        $this->queueManager->findQueueById($id)
            ->willReturn($queue);

        $result = $this->ticketService->findQueueById($id);

        $this->assertSame($queue, $result);
    }

    public function testFindUserById(): void
    {
        $id   = 404;
        $user = $this->createMock(User::class);

        $this->userManager->findById($id)
            ->willReturn($user);

        $result = $this->ticketService->findUserById($id);

        $this->assertSame($user, $result);
    }

    public function testFindPriorityById(): void
    {
        $id         = 505;
        $priority   = $this->createMock(Priority::class);
        $repository = $this->prophesize(EntityRepository::class);

        $this->entityManager->getRepository(Priority::class)
            ->willReturn($repository->reveal());
        $repository->find($id)->willReturn($priority);

        $result = $this->ticketService->findPriorityById($id);

        $this->assertSame($priority, $result);
    }

    public function testFindTypeById(): void
    {
        $id         = 606;
        $type       = $this->createMock(Type::class);
        $repository = $this->prophesize(EntityRepository::class);

        $this->entityManager->getRepository(Type::class)
            ->willReturn($repository->reveal());
        $repository->find($id)->willReturn($type);

        $result = $this->ticketService->findTypeById($id);

        $this->assertSame($type, $result);
    }

    public function testFindStatusById(): void
    {
        $id         = 707;
        $status     = $this->createMock(Status::class);
        $repository = $this->prophesize(EntityRepository::class);

        $this->entityManager->getRepository(Status::class)
            ->willReturn($repository->reveal());
        $repository->find($id)->willReturn($status);

        $result = $this->ticketService->findStatusById($id);

        $this->assertSame($status, $result);
    }

    public function testFindTicketById(): void
    {
        $id         = 808;
        $ticket     = $this->createMock(Ticket::class);
        $repository = $this->prophesize(EntityRepository::class);

        $this->entityManager->getRepository(Ticket::class)
            ->willReturn($repository->reveal());
        $repository->find($id)->willReturn($ticket);

        $result = $this->ticketService->findTicketById($id);

        $this->assertSame($ticket, $result);
    }

    public function testGetQueues(): void
    {
        $queues = [$this->createMock(Queue::class)];

        $this->queueManager->findAll()
            ->willReturn($queues);

        $result = $this->ticketService->getQueues();

        $this->assertSame($queues, $result);
    }

    public function testGetTicketByUuid(): void
    {
        $uuid       = 'ticket-uuid-123';
        $ticket     = $this->createMock(Ticket::class);
        $repository = $this->prophesize(TicketRepository::class);

        $this->entityManager->getRepository(Ticket::class)
            ->willReturn($repository->reveal());
        $repository->findTicketByUuid($uuid)->willReturn($ticket);

        $result = $this->ticketService->getTicketByUuid($uuid);

        $this->assertSame($ticket, $result);
    }

    public function testWaitingWithoutSlaExtendsTheDeadlineByWholeMinutesSinceTheLastReset(): void
    {
        $ticket = (new Ticket())
            ->setId(42)
            ->setWaitingDate(Carbon::parse('2026-07-01 09:00:00 UTC'))
            ->setWaitingResetDate(Carbon::parse('2026-07-01 11:30:00 UTC'))
            ->setDueDate(Carbon::parse('2026-07-01 15:00:00 UTC'));

        $repository = $this->prophesize(TicketRepository::class);
        $repository->findWaitingTicketsToUpdateById()->willReturn([42]);
        $repository->find(42)->willReturn($ticket);
        $this->entityManager->getRepository(Ticket::class)->willReturn($repository->reveal());
        $this->entityManager->flush()->shouldBeCalledOnce();

        Carbon::setTestNow(Carbon::parse('2026-07-01 12:00:45 UTC'));
        try {
            $updates = $this->ticketService->updateWaitingTickets();
        } finally {
            Carbon::setTestNow();
        }

        self::assertSame(30, $ticket->getHeldMinutes());
        self::assertSame('2026-07-01 15:30:00', $updates[42]['now_due']);
    }

    public function testEditingATicketDoesNotFireTheCreatedEvent(): void
    {
        $data = [
            'short_description' => 'Existing ticket',
            'long_description'  => 'Edited, not created',
            'impact'            => Ticket::IMPACT_HIGH,
            'urgency'           => Ticket::URGENCY_HIGH,
            'source'            => Ticket::SOURCE_PHONE,
            'queue_id'          => 1,
            'organisation_id'   => 2,
            'contact_id'        => 3,
            'type_id'           => Type::TYPE_INCIDENT,
            'id'                => 77,
        ];

        $priority = $this->createMock(Priority::class);
        $priority->method('getId')->willReturn(2);

        $type = $this->createMock(Type::class);
        $type->method('getId')->willReturn(Type::TYPE_INCIDENT);

        $organisation = $this->createMock(Organisation::class);
        $organisation->method('hasSla')->willReturn(false);

        $ticket = $this->createMock(Ticket::class);
        $ticket->method('getId')->willReturn(77);
        $ticket->method('getType')->willReturn($type);
        $ticket->method('getPriority')->willReturn($priority);
        $ticket->method('getImpact')->willReturn(Ticket::IMPACT_HIGH);
        $ticket->method('getUrgency')->willReturn(Ticket::URGENCY_HIGH);
        $ticket->method('getStatus')->willReturn($this->createMock(Status::class));

        $priorityRepo = $this->prophesize(EntityRepository::class);
        $statusRepo   = $this->prophesize(EntityRepository::class);
        $typeRepo     = $this->prophesize(EntityRepository::class);
        $ticketRepo   = $this->prophesize(TicketRepository::class);

        $this->entityManager->getRepository(Priority::class)->willReturn($priorityRepo->reveal());
        $this->entityManager->getRepository(Status::class)->willReturn($statusRepo->reveal());
        $this->entityManager->getRepository(Type::class)->willReturn($typeRepo->reveal());
        $this->entityManager->getRepository(Ticket::class)->willReturn($ticketRepo->reveal());

        $priorityRepo->find(2)->willReturn($priority);
        $statusRepo->find(1)->willReturn($this->createMock(Status::class));
        $typeRepo->find(Type::TYPE_INCIDENT)->willReturn($type);
        $ticketRepo->find(77)->willReturn($ticket);
        $ticketRepo->save(Argument::type(Ticket::class))->willReturn($ticket);

        $this->queueManager->findQueueById(1)->willReturn($this->createMock(Queue::class));
        $this->organisationManager->findOrganisationById(2)->willReturn($organisation);
        $this->contactService->findContactById(3)->willReturn($this->createMock(Contact::class));

        // the contact would otherwise be told their ticket was opened, again
        $this->eventManager->trigger('ticket.created', Argument::cetera())->shouldNotBeCalled();

        $this->ticketService->save($data);
    }

    public function testRetypingAwayFromIncidentClearsTheSlaTarget(): void
    {
        $data = [
            'short_description' => 'Was logged as an incident',
            'long_description'  => 'Retyped to a service request',
            'impact'            => Ticket::IMPACT_HIGH,
            'urgency'           => Ticket::URGENCY_HIGH,
            'source'            => Ticket::SOURCE_PHONE,
            'queue_id'          => 1,
            'organisation_id'   => 2,
            'contact_id'        => 3,
            'type_id'           => Type::TYPE_REQUEST,
            'id'                => 55,
        ];

        $priority = $this->createMock(Priority::class);
        $priority->method('getId')->willReturn(2);

        $type = $this->createMock(Type::class);
        $type->method('getId')->willReturn(Type::TYPE_REQUEST);

        $organisation = $this->createMock(Organisation::class);
        $organisation->method('hasSla')->willReturn(true);

        $ticket = $this->createMock(Ticket::class);
        $ticket->method('getType')->willReturn($type);
        $ticket->method('getPriority')->willReturn($priority);
        $ticket->method('getImpact')->willReturn(Ticket::IMPACT_HIGH);
        $ticket->method('getUrgency')->willReturn(Ticket::URGENCY_HIGH);
        $ticket->method('getStatus')->willReturn($this->createMock(Status::class));
        $ticket->expects($this->once())->method('setSlaTarget')->with(null);

        $priorityRepo = $this->prophesize(EntityRepository::class);
        $statusRepo   = $this->prophesize(EntityRepository::class);
        $typeRepo     = $this->prophesize(EntityRepository::class);
        $ticketRepo   = $this->prophesize(TicketRepository::class);

        $this->entityManager->getRepository(Priority::class)->willReturn($priorityRepo->reveal());
        $this->entityManager->getRepository(Status::class)->willReturn($statusRepo->reveal());
        $this->entityManager->getRepository(Type::class)->willReturn($typeRepo->reveal());
        $this->entityManager->getRepository(Ticket::class)->willReturn($ticketRepo->reveal());

        $priorityRepo->find(2)->willReturn($priority);
        $statusRepo->find(1)->willReturn($this->createMock(Status::class));
        $typeRepo->find(Type::TYPE_REQUEST)->willReturn($type);
        $ticketRepo->find(55)->willReturn($ticket);
        $ticketRepo->save(Argument::type(Ticket::class))->willReturn($ticket);

        $this->queueManager->findQueueById(1)->willReturn($this->createMock(Queue::class));
        $this->organisationManager->findOrganisationById(2)->willReturn($organisation);
        $this->contactService->findContactById(3)->willReturn($this->createMock(Contact::class));

        $this->ticketService->save($data);
    }

    public static function contactNotificationChoices(): array
    {
        return [
            'incoming email' => [['source' => Ticket::SOURCE_EMAIL], true],
            'checked'        => [['source' => Ticket::SOURCE_PHONE, 'notify_contact' => '1'], true],
            'unchecked'      => [['source' => Ticket::SOURCE_PHONE, 'notify_contact' => '0'], false],
        ];
    }

    #[DataProvider('contactNotificationChoices')]
    public function testNewTicketEventIncludesContactNotificationChoice(array $options, bool $notifyContact): void
    {
        $data = [
            'short_description' => 'Test ticket',
            'long_description'  => 'Detailed description',
            'impact'            => Ticket::IMPACT_HIGH,
            'urgency'           => Ticket::URGENCY_HIGH,
            'queue_id'          => 1,
            'organisation_id'   => 2,
            'contact_id'        => 3,
            'type_id'           => Type::TYPE_REQUEST,
            ...$options,
        ];

        $priority = $this->createMock(Priority::class);
        $priority->method('getId')->willReturn(2);

        $queue        = $this->createMock(Queue::class);
        $organisation = $this->createMock(Organisation::class);
        $organisation->method('hasSla')->willReturn(false);

        $contact = $this->createMock(Contact::class);
        $type    = (new Type())->setId(Type::TYPE_REQUEST);
        $status  = $this->createMock(Status::class);

        $priorityRepo = $this->prophesize(EntityRepository::class);
        $statusRepo   = $this->prophesize(EntityRepository::class);
        $ticketRepo   = $this->prophesize(TicketRepository::class);

        $this->entityManager->getRepository(Priority::class)
            ->willReturn($priorityRepo->reveal());
        $this->entityManager->getRepository(Status::class)
            ->willReturn($statusRepo->reveal());
        $this->entityManager->getRepository(Ticket::class)
            ->willReturn($ticketRepo->reveal());

        $priorityRepo->find(2)->willReturn($priority);
        $statusRepo->find(1)->willReturn($status);

        $this->queueManager->findQueueById(1)->willReturn($queue);
        $this->organisationManager->findOrganisationById(2)->willReturn($organisation);
        $this->contactService->findContactById(3)->willReturn($contact);
        $typeRepo = $this->prophesize(EntityRepository::class);
        $this->entityManager->getRepository(Type::class)->willReturn($typeRepo->reveal());
        $typeRepo->find(Type::TYPE_REQUEST)->willReturn($type);

        $savedTicket = $this->createMock(Ticket::class);
        $savedTicket->method('getId')->willReturn(999);
        $ticketRepo->save(Argument::type(Ticket::class))->willReturn($savedTicket);

        $this->eventManager->trigger('ticket.created', $this->ticketService, [
            'id'             => 999,
            'notify_contact' => $notifyContact,
        ])->shouldBeCalledOnce();

        $result = $this->ticketService->save($data);

        $this->assertSame($savedTicket, $result);
    }

    /**
     * A due date typed into the form is local time, so it has to be read in
     * the display timezone. Reading it as UTC shifts the stored instant by
     * whatever offset is in force.
     */
    public function testSubmittedDueDateIsReadInTheDisplayTimezone(): void
    {
        $service = $this->serviceWithTimezone('Europe/London');

        $stored = $this->parseSubmitted($service, '2026-10-05 17:00:00');

        $this->assertSame('2026-10-05 16:00:00', $stored->format('Y-m-d H:i:s'));
        $this->assertSame('UTC', $stored->getTimezone()->getName());
    }

    public function testSubmittedDueDateOutsideSummerTimeIsUnshifted(): void
    {
        $service = $this->serviceWithTimezone('Europe/London');

        $stored = $this->parseSubmitted($service, '2026-01-05 17:00:00');

        $this->assertSame('2026-01-05 17:00:00', $stored->format('Y-m-d H:i:s'));
    }

    public function testSubmittedDueDateHonoursANonBritishTimezone(): void
    {
        $service = $this->serviceWithTimezone('America/New_York');

        $stored = $this->parseSubmitted($service, '2026-10-05 17:00:00');

        $this->assertSame('2026-10-05 21:00:00', $stored->format('Y-m-d H:i:s'));
    }

    private function serviceWithTimezone(string $timezone): TicketService
    {
        return new TicketService(
            $this->eventManager->reveal(),
            $this->entityManager->reveal(),
            $this->organisationManager->reveal(),
            $this->siteManager->reveal(),
            $this->contactService->reveal(),
            $this->queueManager->reveal(),
            $this->userManager->reveal(),
            $this->mailService->reveal(),
            $timezone
        );
    }

    private function parseSubmitted(TicketService $service, string $value): DateTimeInterface
    {
        $method = new ReflectionMethod($service, 'parseSubmittedDate');

        return $method->invoke($service, $value);
    }

    public function testUpdateStatusChangesTicketStatus(): void
    {
        $ticketId = 123;
        $statusId = Status::STATUS_RESOLVED;

        $ticket = $this->createMock(Ticket::class);
        $status = $this->createMock(Status::class);
        $status->method('getId')->willReturn($statusId);

        $statusRepo = $this->prophesize(EntityRepository::class);
        $ticketRepo = $this->prophesize(EntityRepository::class);

        $this->entityManager->getRepository(Status::class)
            ->willReturn($statusRepo->reveal());
        $this->entityManager->getRepository(Ticket::class)
            ->willReturn($ticketRepo->reveal());

        $statusRepo->find($statusId)->willReturn($status);
        $ticketRepo->find($ticketId)->willReturn($ticket);

        $ticket->expects($this->once())->method('setStatus')->with($status)->willReturn($ticket);
        $ticket->expects($this->once())
            ->method('setLastResponseDate')
            ->with($this->isInstanceOf(DateTimeInterface::class))
            ->willReturn($ticket);

        $this->entityManager->flush()->shouldBeCalled();

        $result = $this->ticketService->updateStatus($ticketId, $statusId);

        $this->assertSame($status, $result);
    }

    public function testSendNotificationEmailWithinThreshold(): void
    {
        $this->mailService->isEnabled()->willReturn(true);

        $ticket       = $this->createMock(Ticket::class);
        $contact      = $this->createMock(Contact::class);
        $organisation = $this->createMock(Organisation::class);
        $queue        = $this->createMock(Queue::class);
        $agent        = $this->createMock(Agent::class);
        $status       = $this->createMock(Status::class);
        $priority     = $this->createMock(Priority::class);
        $assignedUser = $this->createMock(User::class);

        // Set up ticket data
        $now          = Carbon::now('UTC');
        $dueDate      = $now->copy()->addHour(); // Due in 1 hour
        $lastNotified = $now->copy()->subHours(2); // Last notified 2 hours ago

        $ticket->method('getId')->willReturn(123);
        $ticket->method('getDueDate')->willReturn($dueDate->toDateTime());
        $ticket->method('getLastNotified')->willReturn($lastNotified->toDateTime());
        $ticket->method('getShortDescription')->willReturn('Test ticket');
        $ticket->method('getContact')->willReturn($contact);
        $ticket->method('getOrganisation')->willReturn($organisation);
        $ticket->method('getQueue')->willReturn($queue);
        $ticket->method('getLongDescription')->willReturn('Test description');
        $ticket->method('getImpact')->willReturn(Ticket::IMPACT_HIGH);
        $ticket->method('getUrgency')->willReturn(Ticket::URGENCY_HIGH);
        $ticket->method('getPriority')->willReturn($priority);
        $ticket->method('getStatus')->willReturn($status);
        $ticket->method('getAssignedAgent')->willReturn($assignedUser);
        $ticket->method('getSite')->willReturn(null);
        $ticket->method('getLastResponseDate')->willReturn(null);
        $ticket->method('getCreatedAt')->willReturn($now->copy()->subDay()->toDateTime());

        $contact->method('getFirstName')->willReturn('John');
        $contact->method('getLastName')->willReturn('Smith');
        $contact->method('getWorkEmail')->willReturn('john@example.com');
        $organisation->method('getName')->willReturn('Test Org');
        $queue->method('getMembers')->willReturn(new ArrayCollection([$agent]));
        $agent->method('getEmail')->willReturn('agent@example.com');
        $status->method('getDescription')->willReturn('Open');
        $priority->method('getName')->willReturn('High');
        $assignedUser->method('getFullName')->willReturn('Agent Smith');

        $ticket->expects($this->once())
            ->method('setLastNotified')
            ->with($this->isInstanceOf(DateTimeInterface::class))
            ->willReturn($ticket);
        $this->entityManager->flush()->shouldBeCalled();

        $this->mailService->prepareBody(
            'ticket_mail::ticket_notification',
            Argument::type('array')
        )->willReturn('<html>test</html>');
        $this->mailService->send(
            'agent@example.com',
            Argument::containingString('Ticket #123 due in'),
            '<html>test</html>'
        )->shouldBeCalled();

        $this->ticketService->sendNotificationEmail($ticket, 30, TicketService::DUE_PERIOD_MINUTES);
    }

    public function testSendNotificationEmailReturnsFalseWhenMailDisabled(): void
    {
        $ticket = $this->createMock(Ticket::class);

        $this->mailService->isEnabled()->shouldBeCalled()->willReturn(false);
        $this->mailService->prepareBody(Argument::cetera())->shouldNotBeCalled();
        $this->mailService->send(Argument::cetera())->shouldNotBeCalled();

        $result = $this->ticketService->sendNotificationEmail($ticket, 30, TicketService::DUE_PERIOD_MINUTES);

        $this->assertFalse($result);
    }

    public function testNewTicketNotificationSendsEmailToQueueMembers(): void
    {
        $this->mailService->isEnabled()->willReturn(true);

        $ticket = $this->createMock(Ticket::class);
        $queue  = $this->createMock(Queue::class);
        $agent1 = $this->createMock(Agent::class);
        $agent2 = $this->createMock(Agent::class);

        $ticket->method('getId')->willReturn(456);
        $ticket->method('getQueue')->willReturn($queue);

        $queue->method('getMembers')->willReturn(new ArrayCollection([$agent1, $agent2]));
        $agent1->method('getEmail')->willReturn('agent1@example.com');
        $agent2->method('getEmail')->willReturn('agent2@example.com');

        $this->mailService->prepareBody(
            'ticket_mail::ticket_created_notification',
            Argument::type('array')
        )->willReturn('<html>created</html>');

        $this->mailService->send(
            'agent1@example.com',
            Argument::that(fn (string $subject): bool => str_contains($subject, 'New ticket #456 created')),
            '<html>created</html>'
        )->shouldBeCalled();
        $this->mailService->send(
            'agent2@example.com',
            Argument::that(fn (string $subject): bool => str_contains($subject, 'New ticket #456 created')),
            '<html>created</html>'
        )->shouldBeCalled();

        $this->ticketService->newTicketNotification($ticket);
    }

    public function testNewTicketReplyNotificationIncludesDetails(): void
    {
        $this->mailService->isEnabled()->willReturn(true);

        $ticket   = $this->createMock(Ticket::class);
        $queue    = $this->createMock(Queue::class);
        $member   = $this->createMock(Agent::class);
        $response = $this->createMock(TicketResponse::class);
        $contact  = $this->createMock(Contact::class);

        $ticket->method('getId')->willReturn(789);
        $ticket->method('getShortDescription')->willReturn('Printer issue');
        $ticket->method('getUuid')->willReturn('uuid-123');
        $ticket->method('getQueue')->willReturn($queue);

        $queue->method('getName')->willReturn('Support');
        $queue->method('getMembers')->willReturn(new ArrayCollection([$member]));
        $member->method('getEmail')->willReturn('agent@example.com');

        $response->method('getAgent')->willReturn(null);
        $response->method('getContact')->willReturn($contact);
        $contact->method('getFirstName')->willReturn('Jane');
        $contact->method('getLastName')->willReturn('Doe');
        $contact->method('getWorkEmail')->willReturn('jane@example.com');
        $response->method('getResponse')->willReturn('Hello there, here is an update.');

        $this->mailService->prepareBody(
            'ticket_mail::ticket_reply_notification',
            Argument::type('array')
        )->willReturn('<html>reply</html>');

        $this->mailService->send(
            'agent@example.com',
            Argument::that(fn (string $subject): bool => str_contains($subject, 'Ticket #789 updated by Jane Doe')),
            '<html>reply</html>'
        )->shouldBeCalled();

        $this->ticketService->newTicketReplyNotification($ticket, $response);
    }

    public function testNewTicketNotificationSkippedWhenMailDisabled(): void
    {
        $ticket = $this->createMock(Ticket::class);

        $this->mailService->isEnabled()->shouldBeCalled()->willReturn(false);
        $this->mailService->send(Argument::cetera())->shouldNotBeCalled();

        $this->ticketService->newTicketNotification($ticket);
    }

    public function testConstantsHaveCorrectValues(): void
    {
        $this->assertEquals(1, TicketService::DUE_PERIOD_MINUTES);
        $this->assertEquals(2, TicketService::DUE_PERIOD_HOURS);
        $this->assertEquals(3, TicketService::DUE_PERIOD_DAYS);
        $this->assertEquals(4, TicketService::DUE_PERIOD_WEEKS);
        $this->assertEquals(5, TicketService::DUE_PERIOD_MONTHS);
    }

    public function testFindAgentFromId(): void
    {
        $id         = 999;
        $agent      = $this->createMock(Agent::class);
        $repository = $this->prophesize(EntityRepository::class);

        $this->entityManager->getRepository(Agent::class)
            ->willReturn($repository->reveal());
        $repository->find($id)->willReturn($agent);

        $result = $this->ticketService->findAgentFromId($id);

        $this->assertSame($agent, $result);
    }

    public function testGetEntityManager(): void
    {
        $result = $this->ticketService->getEntityManager();

        $this->assertSame($this->entityManager->reveal(), $result);
    }

    #[DataProvider('duePeriodProvider')]
    public function testSendNotificationEmailWithDifferentPeriods(int $period, string $method): void
    {
        $this->mailService->isEnabled()->willReturn(true);

        $ticket       = $this->createMock(Ticket::class);
        $contact      = $this->createMock(Contact::class);
        $organisation = $this->createMock(Organisation::class);
        $queue        = $this->createMock(Queue::class);
        $status       = $this->createMock(Status::class);
        $priority     = $this->createMock(Priority::class);
        $assignedUser = $this->createMock(User::class);

        $now          = Carbon::now('UTC');
        $dueDate      = $now->copy()->addDay(); // Due tomorrow
        $lastNotified = $now->copy()->subDays(2); // Last notified 2 days ago

        $ticket->method('getId')->willReturn(123);
        $ticket->method('getDueDate')->willReturn($dueDate->toDateTime());
        $ticket->method('getLastNotified')->willReturn($lastNotified->toDateTime());
        $ticket->method('getShortDescription')->willReturn('Test');
        $ticket->method('getContact')->willReturn($contact);
        $ticket->method('getOrganisation')->willReturn($organisation);
        $ticket->method('getQueue')->willReturn($queue);
        $ticket->method('getLongDescription')->willReturn('Test description');
        $ticket->method('getImpact')->willReturn(Ticket::IMPACT_HIGH);
        $ticket->method('getUrgency')->willReturn(Ticket::URGENCY_HIGH);
        $ticket->method('getPriority')->willReturn($priority);
        $ticket->method('getStatus')->willReturn($status);
        $ticket->method('getAssignedAgent')->willReturn($assignedUser);
        $ticket->method('getSite')->willReturn(null);
        $ticket->method('getLastResponseDate')->willReturn(null);
        $ticket->method('getCreatedAt')->willReturn($now->copy()->subDay()->toDateTime());

        $contact->method('getFirstName')->willReturn('Test');
        $contact->method('getLastName')->willReturn('User');
        $contact->method('getWorkEmail')->willReturn('test@example.com');
        $organisation->method('getName')->willReturn('Test Org');
        $queue->method('getMembers')->willReturn(new ArrayCollection([]));
        $status->method('getDescription')->willReturn('Open');
        $priority->method('getName')->willReturn('High');
        $assignedUser->method('getFullName')->willReturn('Agent Smith');

        // Mock the ticket methods that might be called (conditional based on notification logic)
        $ticket->method('setLastNotified')->with($this->isInstanceOf(DateTimeInterface::class))->willReturn($ticket);
        $this->mailService->prepareBody(
            'ticket_mail::ticket_notification',
            Argument::type('array')
        )->willReturn('<html>test</html>');

        // Test that it processes different time periods without error
        $this->ticketService->sendNotificationEmail($ticket, 1, $period);

        // Assert that the method completed without exception
        $this->assertTrue(true);
    }

    public static function duePeriodProvider(): array
    {
        return [
            'minutes' => [TicketService::DUE_PERIOD_MINUTES, 'subMinutes'],
            'hours'   => [TicketService::DUE_PERIOD_HOURS, 'subHours'],
            'days'    => [TicketService::DUE_PERIOD_DAYS, 'subDays'],
            'weeks'   => [TicketService::DUE_PERIOD_WEEKS, 'subWeeks'],
            'months'  => [TicketService::DUE_PERIOD_MONTHS, 'subMonths'],
        ];
    }
}
