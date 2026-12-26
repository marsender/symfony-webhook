<?php

declare(strict_types=1);

namespace App\RemoteEvent;

use App\Service\MattermostBoardService;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\RemoteEvent\Attribute\AsRemoteEventConsumer;
use Symfony\Component\RemoteEvent\Consumer\ConsumerInterface;
use Symfony\Component\RemoteEvent\RemoteEvent;

#[AsRemoteEventConsumer(name: 'facility')]
class FacilityConsumer implements ConsumerInterface
{
	private const string taskType = 'App\Entity\Tache';

	public function __construct(
		private readonly MattermostBoardService $mattermostBoardService,
		private readonly LockFactory $lockFactory,
	) {
	}

	public function consume(RemoteEvent $remoteEvent): void
	{
		// A deleted ticket keeps its card
		if (!in_array($remoteEvent->getName(), ['PLANIFICATION_CREATE', 'PLANIFICATION_UPDATE'], true)) {
			return;
		}

		$data = $remoteEvent->getPayload();
		$ticket = $data['payload'];
		if ('planification' !== $data['entity_type'] || self::taskType !== ($ticket['type']['valeur'] ?? null)) {
			return;
		}

		$recipientId = $ticket['destinataire']['id'] ?? null;
		if (null === $recipientId) {
			throw new \LogicException('Facility recipient is not set');
		}

		// The recipient also receives the webhooks of their own actions on the tickets of other people
		if (!in_array($recipientId, array_column($ticket['utilisateursConcernes'] ?? [], 'id'), true)) {
			return;
		}

		$closed = match ($ticket['statut'] ?? null) {
			'active' => false,
			'realisee', 'annulee' => true,
			default => throw new \LogicException('Facility ticket status is not set or unknown'),
		};

		$number = $ticket['incrementId'] ?? null;
		$name = $ticket['nom'] ?? null;
		if (null === $number || null === $name) {
			throw new \LogicException('Facility ticket number or name is not set');
		}

		$url = $ticket['url'] ?? null;
		// An empty url would match every card of the board that has an empty url
		if (null === $url || '' === $url) {
			throw new \LogicException('Facility ticket url is not set');
		}

		// Two webhooks of a new ticket handled at the same time would both find no card, and create two
		$lock = $this->lockFactory->createLock(sprintf('facility-ticket-%s', $url));
		$lock->acquire(true);
		try {
			$this->mattermostBoardService->syncTicket([
				'repository' => 'facility',
				'user' => sprintf('facility:%s', $recipientId),
				'title' => sprintf('Ticket %s - %s', $number, $name),
				'url' => $url,
				// Without assignee, the card is assigned to its creator, who is the recipient
				'assignees' => [],
				'closed' => $closed,
			]);
		} finally {
			$lock->release();
		}
	}
}
