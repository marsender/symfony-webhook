<?php

declare(strict_types=1);

namespace App\Tests\RemoteEvent;

use App\RemoteEvent\FacilityConsumer;
use App\Service\MattermostBoardService;
use Monolog\Handler\TestHandler;
use Monolog\Logger;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;
use Symfony\Component\RemoteEvent\RemoteEvent;
use Symfony\Component\Yaml\Yaml;

class FacilityConsumerTest extends TestCase
{
	private const string API_URL = 'https://mattermost.test/api/v2';
	private const string TICKET_URL = 'https://facility.example.com/Planification/1234';
	private const string TITLE = 'Ticket 123 - Fix the export';
	private const int DATE_FROM = 1731663780000;
	private const int DATE_TO = 1732400000000;

	/** @var array<string, array> Cards of the board, by id */
	private array $cards = [];

	/** @var list<string> */
	private array $requests = [];

	private TestHandler $logs;

	private LockFactory $lockFactory;

	private ArrayAdapter $cache;

	/** @var list<bool> Whether the ticket was locked during each request */
	private array $locked = [];

	private ?string $configFile = null;

	private bool $apiDown = false;

	protected function setUp(): void
	{
		$this->logs = new TestHandler();
		$this->lockFactory = new LockFactory(new InMemoryStore());
		$this->cache = new ArrayAdapter();
	}

	protected function tearDown(): void
	{
		if (null !== $this->configFile) {
			(new Filesystem())->remove($this->configFile);
		}
	}

	#[DataProvider('createAndUpdate')]
	public function testActiveTicketWithoutCardCreatesTheCard(string $eventType): void
	{
		$this->addCard('https://facility.example.com/Planification/12345');

		$this->consume($eventType);

		$this->assertSame(['GET /boards/board-1/cards?page=0&per_page=0', 'POST /boards/board-1/cards'], $this->requests);
		$card = $this->cards['card-new'];
		$this->assertSame(self::TITLE, $card['title']);
		$this->assertSame('user-jane', $card['createdBy']);
		$this->assertSame(['user-jane'], $card['properties']['assigned-key']);
		$this->assertSame('status-todo', $card['properties']['status-key']);
		$this->assertSame(self::TICKET_URL, $card['properties']['url-key']);
		$this->assertSame(['from'], array_keys(json_decode((string) $card['properties']['date-key'], true)));
	}

	#[DataProvider('createAndUpdate')]
	public function testActiveTicketReopensAndRenamesItsCard(string $eventType): void
	{
		$this->addCard(self::TICKET_URL, 'Old title', 'status-done', ['from' => self::DATE_FROM, 'to' => self::DATE_TO]);

		$this->consume($eventType);

		$this->assertSame(['GET /boards/board-1/cards?page=0&per_page=0', 'PATCH /cards/card-1'], $this->requests);
		$this->assertSame(self::TITLE, $this->cards['card-1']['title']);
		$this->assertSame([
			'status-key' => 'status-todo',
			'url-key' => self::TICKET_URL,
			'date-key' => json_encode(['from' => self::DATE_FROM]),
			'duration-key' => '2',
		], $this->cards['card-1']['properties']);
	}

	/**
	 * @return iterable<string, array{string}>
	 */
	public static function createAndUpdate(): iterable
	{
		yield 'create' => ['PLANIFICATION_CREATE'];
		yield 'update' => ['PLANIFICATION_UPDATE'];
	}

	#[DataProvider('closedStatuses')]
	public function testClosedTicketClosesAndRenamesItsCard(string $status): void
	{
		$this->addCard(self::TICKET_URL, 'Old title');

		$this->consume('PLANIFICATION_UPDATE', ['statut' => $status]);

		$card = $this->cards['card-1'];
		$this->assertSame(self::TITLE, $card['title']);
		$this->assertSame('status-done', $card['properties']['status-key']);
		$this->assertSame('2', $card['properties']['duration-key']);
		$date = json_decode((string) $card['properties']['date-key'], true);
		$this->assertSame(self::DATE_FROM, $date['from']);
		$this->assertGreaterThan(self::DATE_TO, $date['to']);
	}

	#[DataProvider('closedStatuses')]
	public function testClosedTicketWithoutCardChangesNothing(string $status): void
	{
		$this->consume('PLANIFICATION_UPDATE', ['statut' => $status]);

		$this->assertSame(['GET /boards/board-1/cards?page=0&per_page=0'], $this->requests);
	}

	/**
	 * @return iterable<string, array{string}>
	 */
	public static function closedStatuses(): iterable
	{
		yield 'done' => ['realisee'];
		yield 'cancelled' => ['annulee'];
	}

	public function testRenameChangesOnlyTheTitle(): void
	{
		$this->addCard(self::TICKET_URL, 'Old title');
		$properties = $this->cards['card-1']['properties'];

		$this->consume('PLANIFICATION_UPDATE');

		$this->assertSame(['id' => 'card-1', 'title' => self::TITLE, 'properties' => $properties], $this->cards['card-1']);
	}

	#[DataProvider('ignoredEvents')]
	public function testIgnoredEventCallsNoApi(string $eventType, array $ticket, string $entityType = 'planification'): void
	{
		$this->addCard(self::TICKET_URL);

		$this->consume($eventType, $ticket, $entityType);

		$this->assertSame([], $this->requests);
	}

	/**
	 * @return iterable<string, array{0: string, 1: array, 2?: string}>
	 */
	public static function ignoredEvents(): iterable
	{
		$otherAssignee = ['utilisateursConcernes' => [['id' => 8, 'nom' => 'John Doe']]];
		yield 'create, recipient not assigned' => ['PLANIFICATION_CREATE', $otherAssignee];
		yield 'update, recipient not assigned' => ['PLANIFICATION_UPDATE', $otherAssignee];
		yield 'closed, recipient not assigned' => ['PLANIFICATION_UPDATE', ['statut' => 'realisee'] + $otherAssignee];
		yield 'nobody assigned' => ['PLANIFICATION_UPDATE', ['utilisateursConcernes' => []]];
		yield 'delete' => ['PLANIFICATION_DELETE', []];
		yield 'other entity type' => ['PLANIFICATION_UPDATE', [], 'liste'];
		yield 'other type than a task' => ['PLANIFICATION_UPDATE', ['type' => ['valeur' => 'App\Entity\Jalon', 'label' => 'le jalon']]];
	}

	#[DataProvider('statuses')]
	public function testSameWebhookReceivedTwiceChangesNothingTheSecondTime(string $status): void
	{
		if ('active' !== $status) {
			$this->addCard(self::TICKET_URL);
		}
		$this->consume('PLANIFICATION_UPDATE', ['statut' => $status]);
		$this->assertCount(2, $this->requests);
		$cards = $this->cards;
		$this->requests = [];

		$this->consume('PLANIFICATION_UPDATE', ['statut' => $status]);

		$this->assertSame(['GET /boards/board-1/cards?page=0&per_page=0'], $this->requests);
		$this->assertSame($cards, $this->cards);
	}

	/**
	 * @return iterable<string, array{string}>
	 */
	public static function statuses(): iterable
	{
		yield 'active' => ['active'];
		yield from self::closedStatuses();
	}

	public function testMissingFacilityBoardLogsAnErrorAndDoesNotUseTheDefaultBoard(): void
	{
		$config = Yaml::parseFile(__DIR__.'/../fixtures/mattermost_board.yaml');
		unset($config['repos']['facility']);
		$config['repos']['default'] = 'board-closable';
		$this->configFile = (new Filesystem())->tempnam(sys_get_temp_dir(), 'board', '.yaml');
		file_put_contents($this->configFile, Yaml::dump($config, 4));

		$this->consume('PLANIFICATION_CREATE');

		$this->assertSame([], $this->requests);
		$this->assertTrue($this->logs->hasError('Mattermost board not configured'));
	}

	public function testUnmappedRecipientLogsAnErrorAndCreatesNoCard(): void
	{
		$this->consume('PLANIFICATION_CREATE', [
			'destinataire' => ['id' => 9, 'nom' => 'Unknown'],
			'utilisateursConcernes' => [['id' => 9, 'nom' => 'Unknown']],
		]);

		$this->assertSame([], $this->cards);
		$this->assertTrue($this->logs->hasError(['message' => 'Mattermost user not configured', 'context' => ['user' => 'facility:9']]));
	}

	/**
	 * The rename was sent before the closing, but it arrives after it.
	 */
	#[DataProvider('olderDates')]
	public function testOlderWebhookIsIgnored(string $date): void
	{
		$this->addCard(self::TICKET_URL);
		$this->consume('PLANIFICATION_UPDATE', ['statut' => 'realisee']);
		$cards = $this->cards;
		$this->requests = [];

		$this->consume('PLANIFICATION_UPDATE', ['nom' => 'Renamed', 'dateModification' => $date]);

		$this->assertSame([], $this->requests);
		$this->assertSame($cards, $this->cards);
		$this->assertTrue($this->logs->hasInfo('Facility webhook older than the last one applied is ignored'));
		$this->assertFalse($this->isTicketLocked());
	}

	/**
	 * @return iterable<string, array{string}>
	 */
	public static function olderDates(): iterable
	{
		yield 'one microsecond' => ['2026-12-25T10:00:00.499999+01:00'];
		yield 'later hour in another time zone' => ['2026-12-25T10:30:00.000000+02:00'];
	}

	public function testOlderWebhookOfAClosedTicketWithoutCardCreatesNoCard(): void
	{
		$this->consume('PLANIFICATION_UPDATE', ['statut' => 'realisee']);

		$this->consume('PLANIFICATION_CREATE', ['dateModification' => '2026-12-25T09:59:59.000000+01:00']);

		$this->assertSame([], $this->cards);
	}

	public function testOlderWebhookIsAppliedWhenTheNewerOneFailed(): void
	{
		$this->apiDown = true;
		$this->consume('PLANIFICATION_UPDATE');
		$this->assertTrue($this->logs->hasError('Mattermost get cards error'));
		$this->apiDown = false;

		$this->consume('PLANIFICATION_CREATE', ['dateModification' => '2026-12-25T09:59:59.000000+01:00']);

		$this->assertSame(self::TICKET_URL, $this->cards['card-new']['properties']['url-key'] ?? null);
	}

	public function testNewerWebhookIsApplied(): void
	{
		$this->addCard(self::TICKET_URL);
		$this->consume('PLANIFICATION_UPDATE', ['statut' => 'realisee']);

		$this->consume('PLANIFICATION_UPDATE', ['dateModification' => '2026-12-25T09:00:00.500001+00:00']);

		$this->assertSame('status-todo', $this->cards['card-1']['properties']['status-key']);
	}

	public function testAnotherTicketHasItsOwnDate(): void
	{
		$this->consume('PLANIFICATION_CREATE');

		$this->consume('PLANIFICATION_CREATE', ['url' => self::TICKET_URL.'5', 'dateModification' => '2026-12-25T09:00:00.000000+01:00']);

		$this->assertSame(self::TICKET_URL.'5', $this->cards['card-new']['properties']['url-key']);
	}

	#[DataProvider('invalidDates')]
	public function testInvalidDateThrows(string $date): void
	{
		$this->expectException(\LogicException::class);

		$this->consume('PLANIFICATION_UPDATE', ['dateModification' => $date]);
	}

	/**
	 * @return iterable<string, array{string}>
	 */
	public static function invalidDates(): iterable
	{
		yield 'relative' => ['now'];
		yield 'without microseconds' => ['2026-12-25T10:00:00+01:00'];
	}

	public function testTheTicketIsLockedFromTheSearchToTheCreationOfItsCard(): void
	{
		$this->consume('PLANIFICATION_CREATE');

		$this->assertCount(2, $this->requests);
		$this->assertSame([true, true], $this->locked);
		$this->assertFalse($this->isTicketLocked());
	}

	#[DataProvider('requiredFields')]
	public function testMissingFieldThrows(string $field): void
	{
		$this->expectException(\LogicException::class);

		$this->consume('PLANIFICATION_UPDATE', [$field => null]);
	}

	/**
	 * @return iterable<string, array{string}>
	 */
	public static function requiredFields(): iterable
	{
		foreach (['destinataire', 'statut', 'incrementId', 'nom', 'url', 'dateModification'] as $field) {
			yield $field => [$field];
		}
	}

	public function testEmptyUrlThrowsAndKeepsTheCardsWithoutUrl(): void
	{
		$this->addCard('', 'Card without url');
		$cards = $this->cards;

		try {
			$this->consume('PLANIFICATION_UPDATE', ['url' => '']);
			$this->fail('The empty url must be refused');
		} catch (\LogicException) {
			$this->assertSame([], $this->requests);
			$this->assertSame($cards, $this->cards);
		}
	}

	private function isTicketLocked(): bool
	{
		$lock = $this->lockFactory->createLock('facility-ticket-'.self::TICKET_URL);
		$acquired = $lock->acquire();
		$lock->release();

		return !$acquired;
	}

	private function addCard(string $url, string $title = self::TITLE, string $status = 'status-todo', array $date = ['from' => self::DATE_FROM]): void
	{
		$this->cards['card-1'] = ['id' => 'card-1', 'title' => $title, 'properties' => [
			'status-key' => $status,
			'url-key' => $url,
			'date-key' => json_encode($date),
			'duration-key' => '2',
		]];
	}

	private function consume(string $eventType, array $ticket = [], string $entityType = 'planification'): void
	{
		$logger = new Logger('test', [$this->logs]);
		$service = new MattermostBoardService(
			new MockHttpClient($this->answer(...)),
			$logger,
			null === $this->configFile ? dirname(__DIR__) : dirname($this->configFile),
			'',
			'token',
			'',
			'',
			self::API_URL,
			null === $this->configFile ? 'fixtures/mattermost_board.yaml' : basename($this->configFile),
		);

		(new FacilityConsumer($service, $this->lockFactory, $this->cache, $logger))->consume(new RemoteEvent($eventType, '1234', [
			'event_type' => $eventType,
			'entity_type' => $entityType,
			'payload' => array_replace([
				'id' => 1234,
				'incrementId' => 123,
				'nom' => 'Fix the export',
				'type' => ['valeur' => 'App\Entity\Tache', 'label' => 'la tâche'],
				'statut' => 'active',
				'url' => self::TICKET_URL,
				'dateModification' => '2026-12-25T10:00:00.500000+01:00',
				'destinataire' => ['id' => 7, 'nom' => 'Jane Doe'],
				'auteur' => null,
				'utilisateursConcernes' => [['id' => 8, 'nom' => 'John Doe'], ['id' => 7, 'nom' => 'Jane Doe']],
			], $ticket),
		]));
	}

	/**
	 * Board API that stores the cards, and replaces all the properties of a patched card as Focalboard does.
	 */
	private function answer(string $method, string $url, array $options): MockResponse
	{
		$this->requests[] = $method.' '.substr($url, strlen(self::API_URL));
		$this->locked[] = $this->isTicketLocked();
		if ($this->apiDown) {
			return new MockResponse('', ['http_code' => 503]);
		}
		if ('GET' === $method) {
			return new MockResponse((string) json_encode(array_values($this->cards)));
		}

		$body = json_decode((string) $options['body'], true);
		if ('POST' === $method) {
			$this->cards['card-new'] = ['id' => 'card-new'] + $body;

			return new MockResponse('{"id":"card-new"}');
		}

		$id = basename($url);
		$this->cards[$id]['title'] = $body['title'] ?? $this->cards[$id]['title'];
		$this->cards[$id]['properties'] = $body['updatedProperties'] ?? $this->cards[$id]['properties'];

		return new MockResponse('{}');
	}
}
