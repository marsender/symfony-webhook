<?php

namespace App\Webhook;

use Symfony\Component\HttpFoundation\ChainRequestMatcher;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestMatcher\IsJsonRequestMatcher;
use Symfony\Component\HttpFoundation\RequestMatcher\MethodRequestMatcher;
use Symfony\Component\HttpFoundation\RequestMatcherInterface;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\RemoteEvent\RemoteEvent;
use Symfony\Component\Webhook\Client\AbstractRequestParser;
use Symfony\Component\Webhook\Exception\RejectWebhookException;

final class FacilityWebhookParser extends AbstractRequestParser
{
	/**
	 * Request matcher that will catch /webhook/facility path.
	 */
	protected function getRequestMatcher(): RequestMatcherInterface
	{
		return new ChainRequestMatcher([
			new IsJsonRequestMatcher(),
			new MethodRequestMatcher('POST'),
		]);
	}

	/**
	 * Webhook parsing and validation.
	 */
	protected function doParse(Request $request, #[\SensitiveParameter] string $secret): RemoteEvent
	{
		// Facility does not sign its webhooks: the secret is in the URL.
		// Reject every request when no secret is configured.
		// query->get() would answer 406 instead of 401 for an array.
		$token = $request->query->all()['token'] ?? null;
		if ('' === $secret || !is_string($token) || !hash_equals($secret, $token)) {
			throw new RejectWebhookException(Response::HTTP_UNAUTHORIZED, 'Invalid authentication token');
		}

		$data = $request->getPayload()->all();

		$eventType = $data['event_type'] ?? null;
		$entityType = $data['entity_type'] ?? null;
		$payload = $data['payload'] ?? null;
		if (!is_string($eventType) || !is_string($entityType) || !is_array($payload)) {
			throw new RejectWebhookException(Response::HTTP_BAD_REQUEST, 'Request payload does not contain required fields');
		}

		// The consumer ignores the other entity types: do not reject the ones that have no id
		$id = $payload['id'] ?? '';

		return new RemoteEvent($eventType, is_scalar($id) ? (string) $id : '', $data);
	}
}
