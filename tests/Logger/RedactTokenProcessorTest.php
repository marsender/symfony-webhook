<?php

declare(strict_types=1);

namespace App\Tests\Logger;

use App\Logger\RedactTokenProcessor;
use Monolog\Level;
use Monolog\LogRecord;
use PHPUnit\Framework\TestCase;

class RedactTokenProcessorTest extends TestCase
{
	public function testTheTokenIsRemovedFromTheMessageAndTheContext(): void
	{
		$record = (new RedactTokenProcessor())(new LogRecord(
			new \DateTimeImmutable(),
			'request',
			Level::Info,
			'POST https://host/webhook/facility?token=s3cret failed',
			['request_uri' => 'https://host/webhook/facility?a=1&token=s3cret&b=2', 'nested' => ['url' => '/?token=s3cret'], 'status' => 401],
		));

		$this->assertSame('POST https://host/webhook/facility?token=REDACTED failed', $record->message);
		$this->assertSame([
			'request_uri' => 'https://host/webhook/facility?a=1&token=REDACTED&b=2',
			'nested' => ['url' => '/?token=REDACTED'],
			'status' => 401,
		], $record->context);
	}
}
