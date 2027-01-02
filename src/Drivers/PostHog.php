<?php

namespace STS\Metrics\Drivers;

use Exception;
use STS\Metrics\Metric;
use PostHog\PostHog AS PostHogClient;
use Stringable;

class PostHog extends AbstractDriver
{
    public function __construct(protected string $distinctPrefix = '')
    {
    }

    public function flush(): static
    {
        if (empty($this->getMetrics())) {
            return $this;
        }

        $this->flushMetricLogs();

        foreach ($this->getMetrics() as $metric) {
            PostHogClient::capture($this->format($metric));
        }

        $this->metrics = [];

        PostHogClient::flush();

        return $this;
    }

    public function format(Metric $metric): array
    {
        $userId = $this->getUserId();

        return [
            // PostHog v4 replaces a non-scalar ID with a random one, so a UUID object has to be sent as a string.
            'distinctId' => $userId instanceof Stringable ? (string) $userId : $userId,
            'event' => $metric->getName(),
            'properties' => array_merge(
                $metric->getValue()
                    ? ['value' => $metric->getValue()]
                    : [],
                $this->getExtra(),
                $metric->getExtra()
            ),
        ];
    }

    public function getUserId(): mixed
    {
        if ($this->userIdResolver) {
            return call_user_func($this->userIdResolver, $this);
        }

        return $this->distinctPrefix . parent::getUserId();
    }

    /**
     * Pass through PostHog anything we don't handle.
     *
     * @param $method
     * @param $parameters
     *
     * @return mixed
     */
    public function __call($method, $parameters)
    {
        return PostHogClient::$method(...$parameters);
    }
}
