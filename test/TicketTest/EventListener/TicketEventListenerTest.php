<?php

declare(strict_types=1);

namespace TicketTest\EventListener;

use Doctrine\ORM\EntityManagerInterface;
use Laminas\EventManager\Event;
use MailService\Service\MailService;
use OrganisationContact\Entity\Contact;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SlackIntegration\Service\Client;
use Ticket\Entity\Ticket;
use Ticket\EventListener\TicketEventListener;
use Ticket\Repository\TicketRepository;

final class TicketEventListenerTest extends TestCase
{
    public static function notificationSettings(): array
    {
        return [
            'checked'       => [true, true, 1],
            'unchecked'     => [true, false, 0],
            'mail disabled' => [false, true, 0],
        ];
    }

    #[DataProvider('notificationSettings')]
    public function testContactEmailChoiceDoesNotAffectSlack(bool $mailEnabled, bool $notifyContact, int $emails): void
    {
        $contact = (new Contact())->setFirstName('Sam')->setLastName('Jones')->setWorkEmail('sam@example.com');
        $ticket  = (new Ticket())->setId(42)->setContact($contact)->setShortDescription('Printer offline');

        $repository = $this->createStub(TicketRepository::class);
        $repository->method('find')->willReturn($ticket);
        $manager = $this->createStub(EntityManagerInterface::class);
        $manager->method('getRepository')->willReturn($repository);

        $mail = $this->createMock(MailService::class);
        $mail->expects(self::exactly($emails))->method('prepareBody')
            ->with('ticket_mail::ticket_created', ['ticket' => $ticket])->willReturn('Case opened');
        $mail->expects(self::exactly($emails))->method('send')
            ->with('sam@example.com', 'Support Case Open', 'Case opened');

        $slack = $this->createMock(Client::class);
        $slack->method('isEnabled')->willReturn(true);
        $slack->expects(self::once())->method('sendMessage');

        $listener = new TicketEventListener();
        $listener->setEnabled($mailEnabled);
        $listener->setEntityManager($manager);
        $listener->setMailService($mail);
        $listener->setSetSlackClient($slack);
        $listener->onTicketCreated(new Event('ticket.created', null, [
            'id'             => $ticket->getId(),
            'notify_contact' => $notifyContact,
        ]));
    }
}
