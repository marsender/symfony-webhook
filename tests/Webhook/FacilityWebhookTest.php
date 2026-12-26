<?php

declare(strict_types=1);

namespace App\Tests\Webhook;

use App\Webhook\FacilityWebhookParser;
use Monolog\Handler\TestHandler;
use Monolog\Logger;
use Monolog\LogRecord;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Webhook\Exception\RejectWebhookException;

class FacilityWebhookTest extends WebTestCase
{
	private const string SECRET = 'facility-test-secret';

	#[DataProvider('acceptedPayloads')]
	public function testRequestWithTheTokenIsAccepted(array $payload): void
	{
		$this->request('?token='.self::SECRET, $payload);

		$this->assertResponseStatusCodeSame(Response::HTTP_ACCEPTED);
	}

	/**
	 * @return iterable<string, array{array}>
	 */
	public static function acceptedPayloads(): iterable
	{
		yield 'task' => [self::payload()];
		yield 'other entity type' => [['event_type' => 'PROJET_UPDATE', 'entity_type' => 'projet', 'payload' => ['id' => 5, 'nom' => 'Project']]];
		yield 'other entity type without id' => [['event_type' => 'TAG_CREATE', 'entity_type' => 'tag', 'payload' => ['nom' => 'Tag']]];
		yield 'other planification type' => [array_replace_recursive(self::payload(), ['payload' => ['type' => ['valeur' => 'App\Entity\Jalon']]])];
	}

	#[DataProvider('rejectedQueries')]
	public function testRequestWithoutTheTokenIsRejected(string $query): void
	{
		$this->request($query, self::payload());

		$this->assertResponseStatusCodeSame(Response::HTTP_UNAUTHORIZED);
	}

	/**
	 * @return iterable<string, array{string}>
	 */
	public static function rejectedQueries(): iterable
	{
		yield 'missing' => [''];
		yield 'empty' => ['?token='];
		yield 'wrong' => ['?token=another-secret'];
		yield 'array' => ['?token[]='.self::SECRET];
	}

	#[DataProvider('emptySecretQueries')]
	public function testEmptySecretRejectsEveryRequest(string $query): void
	{
		$request = Request::create('/webhook/facility'.$query, 'POST', server: ['CONTENT_TYPE' => 'application/json'], content: (string) json_encode(self::payload()));

		try {
			(new FacilityWebhookParser())->parse($request, '');
			$this->fail('The request must be rejected');
		} catch (RejectWebhookException $e) {
			$this->assertSame(Response::HTTP_UNAUTHORIZED, $e->getStatusCode());
		}
	}

	/**
	 * @return iterable<string, array{string}>
	 */
	public static function emptySecretQueries(): iterable
	{
		yield 'missing token' => [''];
		yield 'empty token' => ['?token='];
	}

	public function testPayloadWithoutRequiredFieldsIsRejected(): void
	{
		$this->request('?token='.self::SECRET, ['event_type' => 'PLANIFICATION_CREATE']);

		$this->assertResponseStatusCodeSame(Response::HTTP_BAD_REQUEST);
	}

	public function testTheTokenIsNotInTheLogs(): void
	{
		$client = self::createClient();
		$logger = self::getContainer()->get('monolog.logger.request');
		$this->assertInstanceOf(Logger::class, $logger);
		$handler = new TestHandler();
		$logger->pushHandler($handler);

		$this->request('?token='.self::SECRET, self::payload(), $client);

		$logs = (string) json_encode(array_map(static fn (LogRecord $record): array => $record->toArray(), $handler->getRecords()));
		$this->assertStringContainsString('token=REDACTED', $logs);
		$this->assertStringNotContainsString(self::SECRET, $logs);
	}

	private function request(string $query, array $payload, ?KernelBrowser $client = null): void
	{
		$client ??= self::createClient();
		$client->request('POST', '/webhook/facility'.$query, server: ['CONTENT_TYPE' => 'application/json'], content: (string) json_encode($payload));
	}

	private static function payload(): array
	{
		return [
			'event_type' => 'PLANIFICATION_CREATE',
			'entity_type' => 'planification',
			'payload' => [
				'id' => 1234,
				'incrementId' => 123,
				'nom' => 'Fix the export',
				'type' => ['valeur' => 'App\Entity\Tache', 'label' => 'la tâche'],
				'statut' => 'active',
				'url' => 'https://facility.example.com/Planification/1234',
				'dateModification' => '2026-12-25T10:00:00.000000+01:00',
				'destinataire' => ['id' => 7, 'nom' => 'Jane Doe'],
				'auteur' => ['id' => 8, 'nom' => 'John Doe'],
				'utilisateursConcernes' => [['id' => 7, 'nom' => 'Jane Doe']],
			],
		];
	}
}
