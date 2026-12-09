<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Service\MattermostBoardService;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\BrowserKit\Cookie;
use Symfony\Component\DomCrawler\Form;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\HttpFoundation\Response;

class BoardControllerTest extends WebTestCase
{
	// Matches the ADMIN_PASSWORD_HASH of .env.test
	private const array ADMIN_CREDENTIALS = ['PHP_AUTH_USER' => 'admin', 'PHP_AUTH_PW' => 'test'];

	public static function protectedPages(): array
	{
		return [['/'], ['/board/'], ['/board/export'], ['/board/export/download']];
	}

	#[DataProvider('protectedPages')]
	public function testAnonymousUserMustLogIn(string $uri): void
	{
		$client = self::createClient();
		$client->request('GET', $uri);

		$this->assertResponseStatusCodeSame(Response::HTTP_UNAUTHORIZED);
		$this->assertResponseHeaderSame('WWW-Authenticate', 'Basic realm="Secured Area"');
	}

	public function testWrongPasswordIsRejected(): void
	{
		$client = self::createClient();
		$client->request('GET', '/board/', server: ['PHP_AUTH_USER' => 'admin', 'PHP_AUTH_PW' => 'wrong']);

		$this->assertResponseStatusCodeSame(Response::HTTP_UNAUTHORIZED);
	}

	public function testLoginIsBlockedAfterFiveWrongPasswords(): void
	{
		$client = self::createClient();
		// Keep the rate limiter state between the requests of the test
		$client->disableReboot();

		for ($i = 0; $i < 5; ++$i) {
			$client->request('GET', '/board/', server: ['PHP_AUTH_USER' => 'admin', 'PHP_AUTH_PW' => 'wrong']);
			$this->assertResponseStatusCodeSame(Response::HTTP_UNAUTHORIZED);
		}

		$client->request('GET', '/board/', server: self::ADMIN_CREDENTIALS);

		$this->assertResponseStatusCodeSame(Response::HTTP_UNAUTHORIZED);
	}

	public function testAdminCanOpenBoard(): void
	{
		$client = self::createClient();
		$client->request('GET', '/board/', server: self::ADMIN_CREDENTIALS);

		$this->assertResponseIsSuccessful();
	}

	public function testWebhooksStayPublic(): void
	{
		$client = self::createClient();
		$client->request('POST', '/webhook/github', server: ['CONTENT_TYPE' => 'application/json'], content: '{}');

		$this->assertResponseNotHasHeader('WWW-Authenticate', 'The webhook route must not ask for a login');
	}

	public function testDownloadDoesNotServeFilesFromTmp(): void
	{
		$tmpFile = '/tmp/symfony-webhook-test.txt';
		file_put_contents($tmpFile, 'not an export');

		try {
			$client = self::createClient();
			$client->request('GET', '/board/export/download/symfony-webhook-test.txt', server: self::ADMIN_CREDENTIALS);

			$this->assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
		} finally {
			unlink($tmpFile);
		}
	}

	public function testDownloadWithoutExportReturnsNotFound(): void
	{
		$client = self::createClient();
		$client->request('GET', '/board/export/download', server: self::ADMIN_CREDENTIALS);

		$this->assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
	}

	public function testDownloadServesTheExportOfTheSession(): void
	{
		$client = self::createClient();
		$this->setSessionExport($client, "## Board export\n");

		$client->request('GET', '/board/export/download', server: self::ADMIN_CREDENTIALS);

		$this->assertResponseIsSuccessful();
		$this->assertResponseHeaderSame('Content-Type', 'text/plain; charset=UTF-8');
		$this->assertResponseHeaderSame('Content-Disposition', 'attachment; filename=board.txt');
		$this->assertSame("## Board export\n", $client->getResponse()->getContent());
	}

	public function testExportUsesTheDailyRateOfTheForm(): void
	{
		$client = $this->createExportClient();

		$client->submit($this->getExportForm($client), ['export_board[dailyRate]' => '400']);

		$this->assertResponseRedirects('/board/export/download');
		$client->followRedirect();
		$this->assertResponseIsSuccessful();
		$this->assertStringContainsString('# Total: 1 days (8 hours) 400 €', (string) $client->getResponse()->getContent());
	}

	public function testExportWithoutDateShowsAFormError(): void
	{
		$client = $this->createExportClient();

		$client->submit($this->getExportForm($client), ['export_board[dateMin]' => '']);

		$this->assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
	}

	/**
	 * A client logged in as admin, whose board service reads one card of 8 hours on 21 November 2026.
	 */
	private function createExportClient(): KernelBrowser
	{
		$client = self::createClient(server: self::ADMIN_CREDENTIALS);
		// Keep the board service below for every request of the test
		$client->disableReboot();

		$card = [
			'id' => 'card-1',
			'title' => 'Card 1',
			'properties' => [
				'date-key' => json_encode(['from' => 1795262400000]),
				'duration-key' => '8',
			],
		];
		$httpClient = new MockHttpClient(new MockResponse((string) json_encode([$card])));
		self::getContainer()->set(MattermostBoardService::class, new MattermostBoardService(
			$httpClient,
			new NullLogger(),
			dirname(__DIR__),
			'https://mattermost.test/api/v4/users/login',
			'test-token',
			'',
			'',
			'https://mattermost.test/plugins/focalboard/api/v2',
			'fixtures/mattermost_board.yaml',
		));

		return $client;
	}

	private function getExportForm(KernelBrowser $client): Form
	{
		$crawler = $client->request('GET', '/board/export');
		$this->assertResponseIsSuccessful();

		return $crawler->selectButton('export_board[export]')->form([
			'export_board[repository]' => 'board-closable',
			'export_board[dateMin]' => '2026-11-01',
			'export_board[dateMax]' => '2026-11-30',
		]);
	}

	private function setSessionExport(KernelBrowser $client, string $content): void
	{
		$session = self::getContainer()->get('session.factory')->createSession();
		$session->set('board_export', $content);
		$session->save();

		$client->getCookieJar()->set(new Cookie($session->getName(), $session->getId()));
	}
}
