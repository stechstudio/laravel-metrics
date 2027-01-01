<?php

namespace STS\Metrics\Drivers;

use DateTimeInterface;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use STS\Metrics\Metric;
use Throwable;

class Axiom extends AbstractDriver
{
    private const MAX_BATCH_SIZE = 10000;

    public function __construct(private array $config)
    {
    }

    public function format(Metric $metric): array
    {
        $time = $metric->getTimestamp() ?? now();

        $event = [
            '_time' => $time instanceof DateTimeInterface ? $time->format('Y-m-d\TH:i:s.uP') : $time,
            'event_id' => (string) Str::uuid(),
            'event' => $metric->getName(),
            'user_id' => (string) $this->getUserId(),
            'namespace' => $metric->getNamespace(),
            'value' => $metric->getValue(),
            'unit' => $metric->getUnit(),
        ];

        // Keep reserved fields protected even when their values are omitted.
        $fields = array_merge($this->tags, $this->getExtra(), $metric->getTags(), $metric->getExtra());

        return array_filter($event + $fields, static fn ($value) => $value !== null);
    }

    public function flush(): static
    {
        if (!$this->metrics) {
            return $this;
        }

        try {
            $this->flushMetricLogs();
            $endpoint = $this->config['endpoint'] ?? null;
            $token = $this->config['token'] ?? null;

            if (!$endpoint) {
                if (!$token || empty($this->config['dataset']) || empty($this->config['region'])) {
                    Log::warning('Axiom requires a token, dataset and region.');
                    return $this;
                }

                $endpoint = 'https://' . $this->config['region'] . '/v1/ingest/' . rawurlencode($this->config['dataset']);
            }

            foreach (array_chunk($this->metrics, self::MAX_BATCH_SIZE) as $batch) {
                $request = Http::withoutRedirecting()->withOptions([
                    'timeout' => $this->config['timeout'] ?? 1,
                    'connect_timeout' => $this->config['connect_timeout'] ?? 0.5,
                ]);

                if ($token) {
                    $request->withToken($token);
                }

                $response = $request->post($endpoint, array_map([$this, 'format'], $batch));

                // Axiom can accept part of a batch and return HTTP 200.
                if (!$response->successful() || $response->json('failed', 0) > 0) {
                    Log::warning('Axiom rejected metrics.', [
                        'status' => $response->status(),
                        'failed' => $response->json('failed', count($batch)),
                    ]);
                }
            }
        } catch (Throwable $exception) {
            Log::warning('Axiom flush failed.', ['exception_type' => $exception::class]);
        } finally {
            $this->metrics = [];
        }

        return $this;
    }
}
