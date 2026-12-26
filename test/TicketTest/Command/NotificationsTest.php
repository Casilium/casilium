<?php

declare(strict_types=1);

namespace TicketTest\Command;

use Carbon\Carbon;
use Doctrine\ORM\EntityManagerInterface;
use MailService\Service\MailService;
use Monolog\Handler\TestHandler;
use Monolog\Logger;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;
use Ticket\Command\Notifications;
use Ticket\Entity\Ticket;
use Ticket\Repository\TicketRepository;
use Ticket\Service\TicketService;

final class NotificationsTest extends TestCase
{
    public static function countdowns(): array
    {
        return [
            'at deadline'       => ['2026-07-03 12:00:00', 'due now', '00:00:00'],
            'under one second'  => ['2026-07-03 11:59:59.500000', 'due now', '00:00:00'],
            'one second'        => ['2026-07-03 11:59:59', 'due in 00:00:01', '00:00:01'],
            'fractional second' => ['2026-07-03 11:30:00.500000', 'due in 00:29:59', '00:29:59'],
            'within two hours'  => ['2026-07-03 10:57:57', 'due in 01:02:03', '01:02:03'],
            'one day'           => ['2026-07-02 12:00:00', 'due in 24:00:00', '24:00:00'],
            'over one day'      => ['2026-07-02 11:00:00', 'due in 25:00:00', '25:00:00'],
            'two days'          => ['2026-07-01 12:00:00', 'due in 48:00:00', '48:00:00'],
        ];
    }

    #[DataProvider('countdowns')]
    public function testSentReminderShowsDueTimeInConsoleAndLog(string $now, string $message, string $countdown): void
    {
        $ticket = (new Ticket())->setId(42)->setDueDate(Carbon::parse('2026-07-03 12:00:00 UTC'));

        $repository = $this->createStub(TicketRepository::class);
        $repository->method('findOverdueTickets')->willReturn([]);
        $manager = $this->createStub(EntityManagerInterface::class);
        $manager->method('getRepository')->willReturn($repository);
        $service = $this->createStub(TicketService::class);
        $service->method('getEntityManager')->willReturn($manager);
        $service->method('findTicketsDueWithin')->willReturn([$ticket]);
        $service->method('sendNotificationEmail')->willReturn(true);
        $mail = $this->createStub(MailService::class);
        $mail->method('isEnabled')->willReturn(true);

        $log    = new TestHandler();
        $tester = new CommandTester(new Notifications($service, $mail, new Logger('test', [$log])));
        Carbon::setTestNow(Carbon::parse($now, 'UTC'));
        try {
            $tester->execute(['target' => '48', 'period' => 'hours']);
        } finally {
            Carbon::setTestNow();
        }

        $tester->assertCommandIsSuccessful();
        self::assertStringContainsString("Sent notification for ticket #42 ($message)", $tester->getDisplay());
        self::assertTrue($log->hasInfo([
            'message' => 'Due ticket notification sent',
            'context' => ['ticket_id' => 42, 'due_in' => $countdown],
        ]));
    }
}
