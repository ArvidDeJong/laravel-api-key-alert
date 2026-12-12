<?php

use Darvis\LaravelApiKeyAlert\Facades\ApiKeyAlert;
use Darvis\LaravelApiKeyAlert\Mail\ApiKeyFailedMail;
use Darvis\LaravelApiKeyAlert\Mail\ApiKeyRecoveredMail;
use Darvis\LaravelApiKeyAlert\Support\KeyName;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;

const PHP_KEY = 'AIzaSyA1234567890abcdefghijklmnopqrstuv';
const JS_KEY = 'AIzaSyB1234567890abcdefghijklmnopqrstuv';

beforeEach(function () {
    config([
        'api-key-alert.mail.to' => 'alerts@example.test',
        'services.google.maps_js_key' => JS_KEY,
        'services.google.maps_php_key' => PHP_KEY,
    ]);
    Mail::fake();
});

afterEach(function () {
    unset($_ENV['GOOGLE_KEY_PHP']);
});

it('names the key of the daily check in the mail and the console', function () {
    config(['api-key-alert.services.google.check.query.key' => 'config:services.google.maps_php_key']);
    Http::fake(['maps.googleapis.com/*' => Http::response($this->googleRequestDenied())]);

    $this->artisan('api-key-alert:check', ['service' => ['google']])
        ->expectsTable(['Service', 'Key', 'Status', 'Detail'], [[
            'google', 'services.google.maps_php_key', 'failed', $this->googleRequestDenied()['error_message'],
        ]])
        ->assertFailed();

    Mail::assertSent(ApiKeyFailedMail::class, fn (ApiKeyFailedMail $mail) => $mail->key() === 'services.google.maps_php_key'
        && $mail->envelope()->subject === '[Test App] The google API key services.google.maps_php_key no longer works'
        && str_contains($mail->render(), 'The google API key services.google.maps_php_key no longer works')
        && ! str_contains($mail->render(), PHP_KEY));
});

it('names the environment variable when the .env is loaded', function () {
    $_ENV['GOOGLE_KEY_PHP'] = PHP_KEY;

    expect(KeyName::of(PHP_KEY))->toBe('GOOGLE_KEY_PHP (services.google.maps_php_key)')
        ->and(KeyName::of(JS_KEY))->toBe('services.google.maps_js_key');
});

it('names the key under required.keys when the .env is not loaded', function () {
    config(['api-key-alert.required.keys' => ['GOOGLE_KEY_PHP' => 'config:services.google.maps_php_key']]);

    expect(KeyName::of(PHP_KEY))->toBe('GOOGLE_KEY_PHP (services.google.maps_php_key)');
});

it('names the key a passive request was sent with', function () {
    Http::fake(['maps.googleapis.com/*' => Http::response($this->googleRequestDenied())]);

    Http::get('https://maps.googleapis.com/maps/api/geocode/json', ['address' => 'Amsterdam', 'key' => PHP_KEY]);

    Mail::assertSent(ApiKeyFailedMail::class, fn (ApiKeyFailedMail $mail) => $mail->context['key'] === 'services.google.maps_php_key'
        && ! str_contains(json_encode($mail->context), 'AIzaSy'));
});

it('names a key sent in a header', function () {
    config(['services.anthropic.key' => 'sk-ant-test-1234567890']);
    Http::fake(['api.anthropic.com/*' => Http::response(['error' => ['message' => 'invalid x-api-key']], 401)]);

    Http::withHeaders(['x-api-key' => 'sk-ant-test-1234567890'])->get('https://api.anthropic.com/v1/models');

    Mail::assertSent(ApiKeyFailedMail::class, fn (ApiKeyFailedMail $mail) => $mail->key() === 'services.anthropic.key');
});

it('keeps the old wording when the key is unknown', function () {
    Http::fake(['maps.googleapis.com/*' => Http::response($this->googleRequestDenied())]);

    Http::get('https://maps.googleapis.com/maps/api/geocode/json', ['key' => 'AIzaSyC1234567890abcdefghijklmnopqrstuv']);

    Mail::assertSent(ApiKeyFailedMail::class, fn (ApiKeyFailedMail $mail) => $mail->key() === null
        && ! array_key_exists('key', $mail->context)
        && $mail->envelope()->subject === '[Test App] The google API key no longer works');
});

it('names the key in the status and the recovery mail', function () {
    ApiKeyAlert::failed('google', 'REQUEST_DENIED', ['key' => 'GOOGLE_KEY_PHP']);

    expect(ApiKeyAlert::failure('google')?->key)->toBe('GOOGLE_KEY_PHP');

    ApiKeyAlert::recovered('google');

    Mail::assertSent(ApiKeyRecoveredMail::class, fn (ApiKeyRecoveredMail $mail) => $mail->key() === 'GOOGLE_KEY_PHP'
        && $mail->envelope()->subject === '[Test App] The google API key GOOGLE_KEY_PHP works again');
});
