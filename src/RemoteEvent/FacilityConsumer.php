<?php

declare(strict_types=1);

namespace App\RemoteEvent;

use App\Service\MattermostBoardService;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\RemoteEvent\Attribute\AsRemoteEventConsumer;
use Symfony\Component\RemoteEvent\Consumer\ConsumerInterface;
use Symfony\Component\RemoteEvent\RemoteEvent;

#[AsRemoteEventConsumer(name: 'facility')]
class FacilityConsumer implements ConsumerInterface
{
	private const string taskType = 'App\Entity\Tache';
	// ISO 8601 with microseconds
	private const string dateFormat = 'Y-m-d\TH:i:s.uP';
	// Webhooks of the same ticket can arrive in the wrong order within a few minutes: one day is more than enough
	private const int lastDateLifetime = 86400;

	public function __construct(
		private readonly MattermostBoardService $mattermostBoardService,
		private readonly LockFactory $lockFactory,
		private readonly CacheItemPoolInterface $cache,
		private readonly LoggerInterface $logger,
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

		$dateValue = $ticket['dateModification'] ?? null;
		$date = is_string($dateValue) ? \DateTimeImmutable::createFromFormat(self::dateFormat, $dateValue) : false;
		if (false === $date) {
			throw new \LogicException('Facility modification date is not set or invalid');
		}

		// Two webhooks of a new ticket handled at the same time would both find no card, and create two
		$lock = $this->lockFactory->createLock(sprintf('facility-ticket-%s', $url));
		$lock->acquire(true);
		try {
			$lastDate = $this->cache->getItem('facility_ticket_'.hash('sha256', $url));
			// An equal date is accepted: Facility sends the same one to each user assigned to the ticket
			if ($lastDate->isHit() && $date < $lastDate->get()) {
				$this->logger->info('Facility webhook older than the last one applied is ignored', [
					'url' => $url,
					'date' => $dateValue,
				]);

				return;
			}

			$synced = $this->mattermostBoardService->syncTicket([
				'repository' => 'facility',
				'user' => sprintf('facility:%s', $recipientId),
				'title' => sprintf('Ticket %s - %s', $number, $name),
				'url' => $url,
				// Without assignee, the card is assigned to its creator, who is the recipient
				'assignees' => [],
				'closed' => $closed,
			]);
			// After a failure, an older webhook that arrives late can still create or update the card
			if ($synced) {
				$this->cache->save($lastDate->set($date)->expiresAfter(self::lastDateLifetime));
			}
		} finally {
			$lock->release();
		}
	}
}
