<?php

namespace App\Tests\Webhook;

use App\Webhook\GithubWebhookParser;
use App\Webhook\GitlabWebhookParser;
use App\Webhook\GlpiWebhookParser;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Webhook\Exception\RejectWebhookException;

abstract class AbstractWebhookTestCase extends WebTestCase
{
	private KernelBrowser $kernelBrowser;

	abstract protected function getProvider(): string;

	abstract protected function getPayloads(): array;

	public function setUp(): void
	{
	}

	protected function initServices(): void
	{
		$this->kernelBrowser = self::createClient();
	}

	protected function testPayloads(): void
	{
		$this->initServices();

		$payloads = $this->getPayloads();

		foreach ($payloads as $payload) {
			$this->assertPayload($payload);
		}
	}

	protected function assertPayload(array $payload): void
	{
		$content = json_encode($payload);

		$this->kernelBrowser->request(method: 'POST', uri: $this->getUri(), server: $this->getHeaders($content, $this->getSecret()), content: $content);

		$statusCode = $this->kernelBrowser->getResponse()->getStatusCode();
		$this->assertEquals(Response::HTTP_ACCEPTED, $statusCode);
	}

	public function testUnsignedRequestIsRejected(): void
	{
		$this->initServices();
		$content = (string) json_encode($this->getPayloads()[0]);

		$this->kernelBrowser->request(method: 'POST', uri: $this->getUri(), server: ['CONTENT_TYPE' => 'application/json'], content: $content);

		$this->assertResponseStatusCodeSame(Response::HTTP_UNAUTHORIZED);
	}

	public function testRequestSignedWithAnotherSecretIsRejected(): void
	{
		$this->initServices();
		$content = (string) json_encode($this->getPayloads()[0]);

		$this->kernelBrowser->request(method: 'POST', uri: $this->getUri(), server: $this->getHeaders($content, 'another secret'), content: $content);

		$this->assertResponseStatusCodeSame(Response::HTTP_UNAUTHORIZED);
	}

	public function testEmptySecretRejectsEveryRequest(): void
	{
		$content = (string) json_encode($this->getPayloads()[0]);
		$request = Request::create($this->getUri(), 'POST', server: $this->getHeaders($content, ''), content: $content);

		$parser = self::getContainer()->get(match ($this->getProvider()) {
			'github' => GithubWebhookParser::class,
			'gitlab' => GitlabWebhookParser::class,
			'glpi' => GlpiWebhookParser::class,
			default => throw new \InvalidArgumentException('Unsupported provider'),
		});

		$this->expectException(RejectWebhookException::class);
		$parser->parse($request, '');
	}

	private function getUri(): string
	{
		return match ($this->getProvider()) {
			'github' => '/webhook/github',
			'gitlab' => '/webhook/gitlab',
			'glpi' => '/webhook/glpi',
			default => throw new \InvalidArgumentException('Unsupported provider'),
		};
	}

	private function getSecret(): string
	{
		return $_ENV[strtoupper($this->getProvider()).'_WEBHOOK_SECRET'];
	}

	/**
	 * GitLab sends the secret as is, GitHub and GLPI send an HMAC of the body.
	 */
	private function getHeaders(string $content, string $secret): array
	{
		$headers = ['CONTENT_TYPE' => 'application/json'];
		if ('gitlab' === $this->getProvider()) {
			$headers['HTTP_X_GITLAB_TOKEN'] = $secret;
		} else {
			$headers['HTTP_X_HUB_SIGNATURE_256'] = 'sha256='.hash_hmac('sha256', $content, $secret);
		}

		return $headers;
	}
}
