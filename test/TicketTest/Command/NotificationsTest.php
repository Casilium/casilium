<?php

declare(strict_types=1);

namespace TicketTest\Command;

use Carbon\Carbon;
use Doctrine\ORM\EntityManagerInterface;
use MailService\Service\MailService;
use Monolog\Logger;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;
use Ticket\Command\Notifications;
use Ticket\Entity\Ticket;
use Ticket\Repository\TicketRepository;
use Ticket\Service\TicketService;

final class NotificationsTest extends TestCase
{
    public function testSentReminderShowsWholeSecondsUntilTheDeadline(): void
    {
        $ticket = (new Ticket())->setId(42)->setDueDate(Carbon::parse('2026-07-01 12:30:00 UTC'));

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

        $tester = new CommandTester(new Notifications($service, $mail, $this->createStub(Logger::class)));
        Carbon::setTestNow(Carbon::parse('2026-07-01 12:00:00.500000 UTC'));
        try {
            $tester->execute(['target' => '1', 'period' => 'hours']);
        } finally {
            Carbon::setTestNow();
        }

        $tester->assertCommandIsSuccessful();
        self::assertStringContainsString('Sent notification for ticket #42 (due in 00:29:59)', $tester->getDisplay());
    }
}
