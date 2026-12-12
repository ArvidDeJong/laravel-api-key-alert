<?php

namespace Darvis\LaravelApiKeyAlert;

use Darvis\LaravelApiKeyAlert\Events\ApiKeyFailed;
use Darvis\LaravelApiKeyAlert\Events\ApiKeyRecovered;
use Darvis\LaravelApiKeyAlert\Mail\ApiKeyFailedMail;
use Darvis\LaravelApiKeyAlert\Mail\ApiKeyRecoveredMail;
use Darvis\LaravelApiKeyAlert\Mail\EnvironmentFailedMail;
use Darvis\LaravelApiKeyAlert\Mail\EnvironmentRecoveredMail;
use Darvis\LaravelApiKeyAlert\Mail\MissingKeysFailedMail;
use Darvis\LaravelApiKeyAlert\Mail\MissingKeysRecoveredMail;
use Darvis\LaravelApiKeyAlert\Support\ApiKeyAlertConfig;
use Darvis\LaravelApiKeyAlert\Support\CheckResult;
use Darvis\LaravelApiKeyAlert\Support\CheckStatus;
use Darvis\LaravelApiKeyAlert\Support\Failure;
use Darvis\LaravelApiKeyAlert\Support\KeyName;
use Darvis\LaravelApiKeyAlert\Support\Redactor;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Events\ResponseReceived;
use Illuminate\Http\Client\RequestException;
use Illuminate\Mail\Mailable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Throwable;

/**
 * Decides whether a key failed or recovered, and sends the alert.
 *
 * Every entry point runs inside someone else's request, so nothing here throws: a broken
 * alert must never break the page that happened to call the API.
 */
class ApiKeyAlertManager
{
    /**
     * The service name of the environment check. Reserved: don't configure a service with it.
     */
    public const ENVIRONMENT = 'environment';

    /**
     * The service name of the required keys check. Reserved: don't configure a service with it.
     */
    public const MISSING_KEYS = 'missing-keys';

    /**
     * Set while an alert is handled or sent. Sending the mail can itself call an API (a mail
     * driver over HTTP); without this flag a dead key of that API would alert about itself
     * in a loop.
     */
    private bool $busy = false;

    /**
     * Set while the daily check sends its request, so the Http listener doesn't inspect the
     * same response a second time.
     */
    private bool $httpMuted = false;

    /**
     * Report a rejected key by hand. A "key" in the context names the key that failed, such as
     * "GOOGLE_KEY_PHP", for a service with more than one key; never pass the key itself.
     *
     * @param  array<string, mixed>  $context
     */
    public function failed(string $service, string $reason, array $context = []): void
    {
        if (! ApiKeyAlertConfig::enabled() || $this->busy) {
            return;
        }

        $this->busy = true;

        try {
            $reason = Redactor::text($reason);
            $context = Redactor::context($context);

            Cache::add($this->downKey($service), array_filter([
                'key' => is_string($context['key'] ?? null) ? $context['key'] : null,
                'reason' => $reason,
                'since' => now()->toDateTimeString(),
            ], fn (mixed $value): bool => $value !== null), now()->addDays(30));

            // Cache::add is atomic, so of two requests failing at once only one sends the mail.
            $alerted = Cache::add($this->throttleKey($service), true, now()->addMinutes(ApiKeyAlertConfig::throttleMinutes()));

            event(new ApiKeyFailed($service, $reason, $context, $alerted));

            if ($alerted) {
                Log::warning("API key alert: {$service} rejected the API key", ['reason' => $reason] + $context);

                $this->deliver($this->failedMail($service, $reason, $context + $this->environment()));
            }
        } catch (Throwable $e) {
            $this->logOwnError($e);
        } finally {
            $this->busy = false;
        }
    }

    /**
     * Report that a key works. Sends the recovery mail only when the key was reported as failed.
     */
    public function recovered(string $service): void
    {
        if (! ApiKeyAlertConfig::enabled() || $this->busy) {
            return;
        }

        $this->busy = true;

        try {
            $down = Cache::get($this->downKey($service));

            // forget() tells whether it removed the entry, so only one request sends the mail.
            if (! is_array($down) || ! Cache::forget($this->downKey($service))) {
                return;
            }

            Cache::forget($this->throttleKey($service));

            $since = is_string($down['since'] ?? null) ? $down['since'] : null;
            $key = is_string($down['key'] ?? null) ? ['key' => $down['key']] : [];

            event(new ApiKeyRecovered($service, $since));

            Log::info("API key alert: {$service} accepts the API key again");

            $this->deliver($this->recoveredMail($service, $since, $key + $this->environment()));
        } catch (Throwable $e) {
            $this->logOwnError($e);
        } finally {
            $this->busy = false;
        }
    }

    /**
     * Whether the service is currently reported as failed.
     */
    public function isFailing(string $service): bool
    {
        return Cache::has($this->downKey($service));
    }

    /**
     * The current failure of the service, or null when its key works.
     */
    public function failure(string $service): ?Failure
    {
        $down = Cache::get($this->downKey($service));

        if (! is_array($down)) {
            return null;
        }

        return new Failure(
            $service,
            is_string($down['reason'] ?? null) ? $down['reason'] : '',
            is_string($down['since'] ?? null) ? $down['since'] : null,
            is_string($down['key'] ?? null) ? $down['key'] : null,
        );
    }

    /**
     * Send a test alert and a test recovery mail right away, without touching the cache, the
     * throttle or the events. Returns false when there are no recipients or the mailer failed.
     */
    public function test(string $service = 'test'): bool
    {
        $recipients = ApiKeyAlertConfig::mailTo();

        if ($recipients === []) {
            return false;
        }

        $context = ['source' => 'api-key-alert:test'] + $this->environment();
        $since = now()->subMinutes(5)->toDateTimeString();

        return $this->send($recipients, new ApiKeyFailedMail($service, 'This is a test alert. The key of '.$service.' is fine.', $context, ApiKeyAlertConfig::throttleMinutes()))
            && $this->send($recipients, new ApiKeyRecoveredMail($service, $since, $this->environment()));
    }

    /**
     * Run a call to the service. A rejected key is reported, then the exception is thrown again:
     * the guard never swallows an exception. A call that returns marks the key as working.
     *
     * @template TReturn
     *
     * @param  callable(): TReturn  $callback
     * @param  bool  $reportAll  Report every exception, not only the ones recognised as a rejected key.
     * @return TReturn
     *
     * @throws Throwable
     */
    public function guard(string $service, callable $callback, bool $reportAll = false): mixed
    {
        try {
            $result = $callback();
        } catch (Throwable $e) {
            $failure = $this->classify($e, $service);
            $reason = $failure['reason'] ?? null;

            if ($reason === null && $reportAll) {
                $reason = $this->messageOf($e);
            }

            if ($reason !== null) {
                $this->failed($service, $reason, array_filter(['key' => $failure['key'] ?? null]) + ['exception' => $e::class]);
            }

            throw $e;
        }

        $this->recovered($service);

        return $result;
    }

    /**
     * Inspect a response of the service, for code that talks to the API without the Http client.
     * Returns false when the response shows a rejected key.
     */
    public function inspectResponse(string $service, int $status, string $body, ?string $url = null): bool
    {
        return $this->inspect($service, $status, $body, $url, $url !== null ? KeyName::fromRequest($url) : null);
    }

    /**
     * Send the daily check request of one service.
     */
    public function check(string $service): CheckResult
    {
        $check = ApiKeyAlertConfig::check($service);

        if ($check === null) {
            return new CheckResult($service, CheckStatus::Skipped);
        }

        $key = KeyName::fromRequest(
            $check['url'].'?'.http_build_query($check['query']),
            $check['headers'] + ($check['token'] !== null ? ['Authorization' => 'Bearer '.$check['token']] : []),
        );

        $request = Http::timeout(15)->withHeaders($check['headers'])->withQueryParameters($check['query']);

        if ($check['token'] !== null) {
            $request = $request->withToken($check['token']);
        }

        $this->httpMuted = true;

        try {
            $response = $request->send($check['method'], $check['url']);
        } catch (ConnectionException $e) {
            return new CheckResult($service, CheckStatus::Inconclusive, Redactor::text($e->getMessage()), $key);
        } finally {
            $this->httpMuted = false;
        }

        $reason = ApiKeyAlertConfig::detectorFor($service)->detect($response->status(), $response->body());

        if ($reason !== null) {
            $this->failed($service, $reason, array_filter(['key' => $key]) + ['url' => $check['url'], 'status' => $response->status(), 'source' => 'daily check']);

            return new CheckResult($service, CheckStatus::Failed, Redactor::text($reason), $key);
        }

        if ($response->successful()) {
            $this->recovered($service);

            return new CheckResult($service, CheckStatus::Ok, null, $key);
        }

        return new CheckResult($service, CheckStatus::Inconclusive, "HTTP {$response->status()}", $key);
    }

    /**
     * Compare the settings under "environment.expected" with the live config, for a server that
     * was deployed with APP_DEBUG still on or APP_ENV still "local". Every call that finds a wrong
     * value reports it again, so the daily check keeps reminding until it is fixed.
     */
    public function checkEnvironment(): CheckResult
    {
        $expected = ApiKeyAlertConfig::expectedEnvironment();

        if ($expected === []) {
            return new CheckResult(self::ENVIRONMENT, CheckStatus::Skipped);
        }

        $wrong = [];

        foreach ($expected as $key => $value) {
            $actual = config($key);

            if ($actual !== $value) {
                $wrong[$key] = ['actual' => $actual, 'expected' => $value];
            }
        }

        if ($wrong === []) {
            $this->recovered(self::ENVIRONMENT);

            return new CheckResult(self::ENVIRONMENT, CheckStatus::Ok);
        }

        $reason = implode('; ', array_map(
            fn (string $key, array $setting): string => $key.' is '.json_encode($setting['actual']).', expected '.json_encode($setting['expected']),
            array_keys($wrong),
            $wrong,
        ));

        $this->failed(self::ENVIRONMENT, $reason, ['settings' => $wrong, 'source' => 'daily check']);

        return new CheckResult(self::ENVIRONMENT, CheckStatus::Failed, $reason);
    }

    /**
     * Check that none of the values under "required.keys" is empty, for a server where a key was
     * never set or went missing in a deploy. Only the names reach the reason and the mail, never
     * a value. Every call that finds an empty key reports it again, so the daily check keeps
     * reminding until every key is set.
     */
    public function checkRequiredKeys(): CheckResult
    {
        $keys = ApiKeyAlertConfig::requiredKeys();

        if ($keys === []) {
            return new CheckResult(self::MISSING_KEYS, CheckStatus::Skipped);
        }

        $missing = array_keys(array_filter($keys, fn (string $value): bool => $value === ''));

        if ($missing === []) {
            $this->recovered(self::MISSING_KEYS);

            return new CheckResult(self::MISSING_KEYS, CheckStatus::Ok);
        }

        $reason = 'Missing: '.implode(', ', $missing);

        $this->failed(self::MISSING_KEYS, $reason, ['keys' => $missing, 'source' => 'daily check']);

        return new CheckResult(self::MISSING_KEYS, CheckStatus::Failed, $reason);
    }

    /**
     * Listener for every response of the Laravel Http client.
     *
     * @internal
     */
    public function handleResponse(ResponseReceived $event): void
    {
        if ($this->httpMuted || $this->busy || ! ApiKeyAlertConfig::detectHttp()) {
            return;
        }

        try {
            $url = $event->request->url();
            $service = ApiKeyAlertConfig::serviceForHost((string) parse_url($url, PHP_URL_HOST));

            if ($service !== null) {
                $key = KeyName::fromRequest($url, $event->request->headers());

                $this->inspect($service, $event->response->status(), $event->response->body(), $url, $key);
            }
        } catch (Throwable $e) {
            $this->logOwnError($e);
        }
    }

    /**
     * Callback for every exception the application reports.
     *
     * @internal
     */
    public function handleReportedException(Throwable $exception): void
    {
        if ($this->busy || ! ApiKeyAlertConfig::detectExceptions()) {
            return;
        }

        try {
            $failure = $this->classify($exception);

            if ($failure !== null) {
                $this->failed($failure['service'], $failure['reason'], array_filter(['key' => $failure['key']]) + ['exception' => $exception::class]);
            }
        } catch (Throwable $e) {
            $this->logOwnError($e);
        }
    }

    /**
     * Inspect a response with the name of the key it was sent with, when known.
     */
    private function inspect(string $service, int $status, string $body, ?string $url, ?string $key): bool
    {
        $reason = ApiKeyAlertConfig::detectorFor($service)->detect($status, $body);

        if ($reason !== null) {
            $this->failed($service, $reason, array_filter(['key' => $key, 'url' => $url, 'status' => $status]));

            return false;
        }

        if ($status >= 200 && $status < 300) {
            $this->recovered($service);
        }

        return true;
    }

    /**
     * Recognise a rejected key in an exception: the HTTP response it carries, or a class listed
     * under a service's "exceptions". "key" is the name of the key, when the request is attached.
     *
     * @return array{service: string, reason: string, key: string|null}|null
     */
    protected function classify(Throwable $exception, ?string $service = null): ?array
    {
        [$status, $body, $host, $key] = $this->responseOf($exception);

        if ($status !== null) {
            $service ??= ApiKeyAlertConfig::serviceForHost($host);
            $reason = $service !== null ? ApiKeyAlertConfig::detectorFor($service)->detect($status, $body) : null;

            if ($service !== null && $reason !== null) {
                return ['service' => $service, 'reason' => $reason, 'key' => $key];
            }
        }

        $listedFor = ApiKeyAlertConfig::serviceForException($exception);

        if ($listedFor !== null && ($service === null || $service === $listedFor)) {
            return ['service' => $listedFor, 'reason' => $this->messageOf($exception), 'key' => $key];
        }

        return null;
    }

    /**
     * The status, body and host of the HTTP response an exception carries, and the name of the
     * key the request was sent with, if any.
     *
     * @return array{0: int|null, 1: string, 2: string, 3: string|null}
     */
    private function responseOf(Throwable $exception): array
    {
        if ($exception instanceof RequestException) {
            $response = $exception->response;
            $uri = $response->effectiveUri();

            return [$response->status(), $response->body(), (string) $uri?->getHost(), $uri !== null ? KeyName::fromRequest((string) $uri) : null];
        }

        // Guzzle and the SDKs built on it (Mollie, for one) attach the PSR-7 request and response.
        $response = method_exists($exception, 'getResponse') ? $exception->getResponse() : null;

        if (! $response instanceof ResponseInterface) {
            return [null, '', '', null];
        }

        $request = method_exists($exception, 'getRequest') ? $exception->getRequest() : null;

        if (! $request instanceof RequestInterface) {
            return [$response->getStatusCode(), (string) $response->getBody(), '', null];
        }

        return [
            $response->getStatusCode(),
            (string) $response->getBody(),
            $request->getUri()->getHost(),
            KeyName::fromRequest((string) $request->getUri(), $request->getHeaders()),
        ];
    }

    private function messageOf(Throwable $exception): string
    {
        // Mollie's getMessage() appends the request body; getPlainMessage() is only the error.
        $message = method_exists($exception, 'getPlainMessage') ? (string) $exception->getPlainMessage() : $exception->getMessage();

        return mb_strimwidth(trim($message) !== '' ? trim($message) : $exception::class, 0, 500, '…');
    }

    /**
     * @param  array<string, mixed>  $context
     */
    private function failedMail(string $service, string $reason, array $context): Mailable
    {
        if ($service === self::ENVIRONMENT) {
            return new EnvironmentFailedMail($reason, $context);
        }

        if ($service === self::MISSING_KEYS) {
            return new MissingKeysFailedMail($reason, $context);
        }

        return new ApiKeyFailedMail($service, $reason, $context, ApiKeyAlertConfig::throttleMinutes());
    }

    /**
     * @param  array<string, mixed>  $context
     */
    private function recoveredMail(string $service, ?string $since, array $context): Mailable
    {
        if ($service === self::ENVIRONMENT) {
            return new EnvironmentRecoveredMail($since, $context);
        }

        if ($service === self::MISSING_KEYS) {
            return new MissingKeysRecoveredMail($since, $context);
        }

        return new ApiKeyRecoveredMail($service, $since, $context);
    }

    /**
     * Send the mail without slowing down the request that found the failure: through the
     * queue when configured, else after the response is sent, or right away in the console.
     */
    private function deliver(Mailable $mail): void
    {
        $recipients = ApiKeyAlertConfig::mailTo();

        if ($recipients === []) {
            Log::warning('API key alert: no recipients, set API_KEY_ALERT_MAIL_TO to receive alerts by mail');

            return;
        }

        if (ApiKeyAlertConfig::queueMail()) {
            Mail::to($recipients)->queue($mail);

            return;
        }

        if (app()->runningInConsole()) {
            $this->send($recipients, $mail);

            return;
        }

        app()->terminating(fn () => $this->send($recipients, $mail));
    }

    /**
     * @param  array<int, string>  $recipients
     */
    private function send(array $recipients, Mailable $mail): bool
    {
        $wasBusy = $this->busy;
        $this->busy = true;

        try {
            Mail::to($recipients)->send($mail);

            return true;
        } catch (Throwable $e) {
            $this->logOwnError($e);

            return false;
        } finally {
            $this->busy = $wasBusy;
        }
    }

    /**
     * @return array<string, string>
     */
    private function environment(): array
    {
        return array_filter([
            'app' => (string) config('app.name'),
            'environment' => (string) app()->environment(),
            'app_url' => (string) config('app.url'),
            'server' => (string) gethostname(),
            'time' => now()->toDateTimeString(),
        ]);
    }

    private function logOwnError(Throwable $e): void
    {
        Log::error('API key alert: '.Redactor::text($e->getMessage()), ['exception' => $e::class]);
    }

    private function downKey(string $service): string
    {
        return 'api-key-alert:down:'.$service;
    }

    private function throttleKey(string $service): string
    {
        return 'api-key-alert:alerted:'.$service;
    }
}
