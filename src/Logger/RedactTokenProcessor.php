<?php

declare(strict_types=1);

namespace App\Logger;

use Monolog\Attribute\AsMonologProcessor;
use Monolog\LogRecord;

/**
 * Remove the token query parameter from the logs: Symfony logs the full URL of each request,
 * and the URL of the Facility webhook contains its secret.
 */
#[AsMonologProcessor]
final class RedactTokenProcessor
{
	public function __invoke(LogRecord $record): LogRecord
	{
		$context = $record->context;
		array_walk_recursive($context, function (mixed &$value): void {
			if (is_string($value)) {
				$value = $this->redact($value);
			}
		});

		return $record->with(message: $this->redact($record->message), context: $context);
	}

	private function redact(string $text): string
	{
		return (string) preg_replace('/([?&]token=)[^&#\s"\']*/i', '$1REDACTED', $text);
	}
}
