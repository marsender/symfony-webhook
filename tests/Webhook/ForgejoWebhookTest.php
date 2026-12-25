<?php

declare(strict_types=1);

namespace App\Tests\Webhook;

use App\RemoteEvent\GithubConsumer;
use App\Service\MattermostBoardService;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Log\NullLogger;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\RemoteEvent\RemoteEvent;

/**
 * Forgejo sends its webhooks to /webhook/github: it signs and names the fields as GitHub does.
 *
 * @see https://codeberg.org/forgejo/forgejo/src/tag/v15.0.3/modules/structs/hook.go
 */
class ForgejoWebhookTest extends AbstractWebhookTestCase
{
	private const string ISSUE_URL = 'https://git.example.com/marsender/symfony-webhook/issues/1';

	protected function getProvider(): string
	{
		return 'github';
	}

	protected function getPayloads(): array
	{
		return [
			$this->getIssuePayload('opened', null),
			$this->getIssuePayload('opened', [['login' => 'marsender', 'username' => 'marsender']]),
			$this->getIssuePayload('closed', null),
			$this->getIssuePayload('reopened', null),
		];
	}

	public function testForgejoWebhook(): void
	{
		$this->testPayloads();
	}

	public function testOpenWithoutAssigneeAssignsTheCardToTheSender(): void
	{
		$requests = $this->consume($this->getIssuePayload('opened', null));

		$this->assertSame(['POST'], array_column($requests, 'method'));
		$card = $requests[0]['body'];
		$this->assertSame('symfony-webhook - Forgejo issue', $card['title']);
		$this->assertSame(self::ISSUE_URL, $card['properties']['url-key']);
		$this->assertSame(['user-marsender'], $card['properties']['assigned-key']);
	}

	public function testOpenWithTheNoCardLabelCreatesNoCard(): void
	{
		$this->assertSame([], $this->consume($this->getIssuePayload('opened', null, ['ready-for-agent', 'no-card'])));
	}

	public function testOpenWithAnotherLabelCreatesACard(): void
	{
		$requests = $this->consume($this->getIssuePayload('opened', null, ['ready-for-agent']));

		$this->assertSame(['POST'], array_column($requests, 'method'));
	}

	public function testCloseWithTheNoCardLabelUpdatesTheExistingCard(): void
	{
		$requests = $this->consume($this->getIssuePayload('closed', null, ['no-card']));

		$this->assertSame(['GET', 'PATCH'], array_column($requests, 'method'));
	}

	#[DataProvider('provideStateChanges')]
	public function testStateChangeUpdatesTheCardStatus(string $action, string $currentStatus, string $expectedStatus): void
	{
		$requests = $this->consume($this->getIssuePayload($action, null), $currentStatus);

		$this->assertSame(['GET', 'PATCH'], array_column($requests, 'method'));
		$this->assertSame($expectedStatus, $requests[1]['body']['updatedProperties']['status-key'] ?? null);
	}

	public static function provideStateChanges(): iterable
	{
		yield 'close' => ['closed', 'status-todo', 'status-done'];
		yield 'reopen' => ['reopened', 'status-done', 'status-todo'];
	}

	/**
	 * @return list<array{method: string, body: ?array}> The requests sent to the board API
	 */
	private function consume(array $payload, string $cardStatus = 'status-todo'): array
	{
		$requests = [];
		$client = new MockHttpClient(function (string $method, string $url, array $options) use (&$requests, $cardStatus): MockResponse {
			$body = $options['body'] ?? '';
			$requests[] = ['method' => $method, 'body' => '' === $body ? null : json_decode($body, true)];

			return new MockResponse((string) json_encode('GET' === $method
				? [['id' => 'card-1', 'properties' => ['url-key' => self::ISSUE_URL, 'status-key' => $cardStatus]]]
				: ['id' => 'card-1']));
		});

		$service = new MattermostBoardService($client, new NullLogger(), dirname(__DIR__, 2), '', 'token', '', '', 'https://mattermost.test/api/v2', 'tests/fixtures/mattermost_board.yaml');
		(new GithubConsumer($service))->consume(new RemoteEvent($payload['repository']['full_name'], $payload['sender']['login'], $payload));

		return $requests;
	}

	/**
	 * Forgejo sends null, not an empty array, when the issue has no assignee.
	 *
	 * @param list<string> $labels
	 */
	private function getIssuePayload(string $action, ?array $assignees, array $labels = []): array
	{
		return [
			'action' => $action,
			'number' => 1,
			'issue' => [
				'id' => 1,
				'url' => 'https://git.example.com/api/v1/repos/marsender/symfony-webhook/issues/1',
				'html_url' => self::ISSUE_URL,
				'number' => 1,
				'title' => 'Forgejo issue',
				'labels' => array_map(static fn (string $name): array => ['id' => 1, 'name' => $name], $labels),
				'assignee' => $assignees[0] ?? null,
				'assignees' => $assignees,
				'state' => 'closed' === $action ? 'closed' : 'open',
				'pull_request' => null,
			],
			'repository' => [
				'name' => 'symfony-webhook',
				'full_name' => 'marsender/symfony-webhook',
			],
			'sender' => ['login' => 'marsender', 'username' => 'marsender'],
			'commit_id' => '',
		];
	}
}
