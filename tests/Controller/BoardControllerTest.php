<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\BrowserKit\Cookie;
use Symfony\Component\HttpFoundation\Response;

class BoardControllerTest extends WebTestCase
{
	// Matches the ADMIN_PASSWORD_HASH of .env.test
	private const array ADMIN_CREDENTIALS = ['PHP_AUTH_USER' => 'admin', 'PHP_AUTH_PW' => 'test'];

	public static function protectedPages(): array
	{
		return [['/'], ['/board/'], ['/board/export'], ['/board/export/download'], ['/test/'], ['/test/board']];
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

	private function setSessionExport(KernelBrowser $client, string $content): void
	{
		$session = self::getContainer()->get('session.factory')->createSession();
		$session->set('board_export', $content);
		$session->save();

		$client->getCookieJar()->set(new Cookie($session->getName(), $session->getId()));
	}
}
