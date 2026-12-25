<?php

declare(strict_types=1);

namespace App\Tests\RemoteEvent;

use App\RemoteEvent\GitlabConsumer;
use App\Service\MattermostBoardService;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\RemoteEvent\RemoteEvent;

class GitlabConsumerTest extends TestCase
{
	public function testOpenWithTheNoCardLabelCreatesNoCard(): void
	{
		$this->assertSame(0, $this->countRequests(['ready-for-agent', 'no-card']));
	}

	public function testOpenWithAnotherLabelCreatesACard(): void
	{
		$this->assertSame(1, $this->countRequests(['ready-for-agent']));
	}

	/**
	 * Count the requests sent to the board API when an issue is opened with these labels.
	 *
	 * @param list<string> $labels
	 */
	private function countRequests(array $labels): int
	{
		$client = new MockHttpClient(static fn (): MockResponse => new MockResponse('{"id":"card-1"}'));
		$service = new MattermostBoardService($client, new NullLogger(), dirname(__DIR__), '', 'token', '', '', 'https://mattermost.test/api/v2', 'fixtures/mattermost_board.yaml');

		(new GitlabConsumer($service))->consume(new RemoteEvent('facility-project/backend', 'marsender', [
			'event_type' => 'issue',
			'object_attributes' => [
				'title' => 'GitLab issue',
				'url' => 'https://gitlab.com/facility-project/backend/-/issues/1',
				'action' => 'open',
			],
			'labels' => array_map(static fn (string $title): array => ['id' => 1, 'title' => $title], $labels),
		]));

		return $client->getRequestsCount();
	}
}
