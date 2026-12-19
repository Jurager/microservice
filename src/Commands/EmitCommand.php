<?php

declare(strict_types=1);

namespace Jurager\Microservice\Commands;

use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Contracts\Console\PromptsForMissingInput;
use JsonException;
use Jurager\Microservice\Bus\MessageBus;
use Throwable;

#[Signature('microservice:emit
             {type    : Event type (e.g. "sfm.site.updated")}
             {payload : JSON-encoded payload (e.g. \'{"site_id":1}\')}')]
#[Description('Publish a test event to the message bus.')]
class EmitCommand extends Command implements PromptsForMissingInput
{
    protected function promptForMissingArgumentsUsing(): array
    {
        return [
            'type' => ['What event type would you like to publish?', 'e.g. product.updated'],
            'payload' => ['What JSON payload should be sent?', 'e.g. {"product_id":1}'],
        ];
    }

    public function handle(MessageBus $bus): void
    {
        if (! $bus->enabled()) {
            $this->fail('MessageBus is disabled (config: microservice.bus.enabled).');
        }

        $type = trim((string) $this->argument('type'));

        if ($type === '') {
            $this->fail('Event type cannot be empty.');
        }

        $payload = $this->decodePayload((string) $this->argument('payload'));

        try {
            $bus->publish($type, $payload);
        } catch (Throwable $exception) {
            $this->fail("Failed to publish [$type]: {$exception->getMessage()}");
        }

        $this->components->info("Published event [$type].");
    }

    /** @return array<array-key, mixed> */
    private function decodePayload(string $json): array
    {
        try {
            $payload = json_decode($json, associative: true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            $this->fail("Invalid JSON payload: {$exception->getMessage()}");
        }

        if (! is_array($payload)) {
            $this->fail('Payload must be a JSON object or array.');
        }

        return $payload;
    }
}
