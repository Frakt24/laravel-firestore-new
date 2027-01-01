<?php

namespace Frakt24\LaravelFirestore;

use Google\Client;
use Google\Exception;
use GuzzleHttp\Client as HttpClient;
use GuzzleHttp\Exception\GuzzleException;
use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Psr\Http\Message\RequestInterface;
use Frakt24\LaravelFirestore\Exceptions\ApiException;
use Frakt24\LaravelFirestore\Exceptions\AuthenticationException;
use Frakt24\LaravelFirestore\Exceptions\TransactionException;
use Throwable;

class Firestore
{
    /**
     * The Google API client instance.
     */
    protected Client $client;

    /**
     * The HTTP client instance.
     */
    protected HttpClient $httpClient;

    /**
     * The HTTP client used to fetch access tokens from Google.
     */
    protected HttpClient $authHttpClient;

    /**
     * The Firestore project ID.
     */
    protected string $projectId;

    /**
     * The Firestore database ID (defaults to '(default)').
     */
    protected string $databaseId;

    /**
     * The base API URL for Firestore.
     */
    protected string $baseUrl = 'https://firestore.googleapis.com/v1';

    /**
     * Whether to use token caching.
     */
    protected bool $useTokenCache;

    /**
     * How long to cache the token in seconds.
     */
    protected int $tokenCacheTime;

    /**
     * Stable fingerprint of the credentials used by this instance.
     */
    protected string $credentialsFingerprint = '';

    /**
     * Create a new Firestore instance.
     * @throws AuthenticationException|Exception
     */
    public function __construct(array $config, ?callable $httpHandler = null)
    {
        $this->projectId  = $config['project_id']   ?? '';
        $this->databaseId = $config['database_id']  ?? '(default)';
        if (! str_ends_with($this->baseUrl, '/')) {
            $this->baseUrl .= '/';
        }

        $this->client = new Client();
        $this->client->setApplicationName('Laravel Firestore');
        $this->client->setScopes([
            'https://www.googleapis.com/auth/datastore',
            'https://www.googleapis.com/auth/cloud-platform',
        ]);

        $keyFile = $this->resolveKeyFilePath(
            $config['key_file_path'] ?? null
        );
        if ($keyFile && file_exists($keyFile)) {
            $this->client->setAuthConfig($keyFile);
            $this->credentialsFingerprint = $this->fingerprintFromKeyFile($keyFile);
        } elseif ($adc = getenv('GOOGLE_APPLICATION_CREDENTIALS')) {
            $this->client->useApplicationDefaultCredentials();
            $this->credentialsFingerprint = is_string($adc) && file_exists($adc)
                ? $this->fingerprintFromKeyFile($adc)
                : substr(hash('sha256', (string) $adc), 0, 16);
        } else {
            throw AuthenticationException::credentialsNotFound();
        }

        $this->authHttpClient = new HttpClient([
            'handler' => HandlerStack::create($httpHandler),
            'timeout' => self::AUTH_TIMEOUT,
        ]);

        $stack = HandlerStack::create($httpHandler);
        $stack->push(Middleware::mapRequest(function (RequestInterface $request) {
            return $request->withHeader('Authorization', 'Bearer ' . $this->getAccessToken());
        }));

        $this->httpClient = new HttpClient([
            'handler'       => $stack,
            'base_uri'      => $this->baseUrl,
            'http_version'  => 2.0,
            'headers'       => [
                'Content-Type'  => 'application/json',
                'Connection'    => 'keep-alive',
            ],
            'curl' => [
                CURLOPT_TCP_KEEPALIVE => 1,
                CURLOPT_TCP_KEEPIDLE  => 120,
            ],
            'timeout'         => 5.0,
            'connect_timeout' => 1.0,
        ]);
    }

    /**
     * Safety margin (seconds) to refresh tokens before their real Google expiry.
     */
    private const TOKEN_EXPIRY_BUFFER = 120;

    /**
     * How long (seconds) one process may hold the renewal lock. Longer than AUTH_TIMEOUT.
     */
    private const RENEWAL_LOCK_SECONDS = 10;

    /**
     * How long (seconds) to wait for another process to renew the token.
     */
    private const RENEWAL_WAIT_SECONDS = 5;

    /**
     * How long (seconds) Google may take to answer a token request.
     */
    private const AUTH_TIMEOUT = 5.0;

    protected function getAccessToken(): string
    {
        $cacheKey = 'firestore_token_' . $this->projectId . ':' . $this->credentialsFingerprint;
        $token = Cache::get($cacheKey);
        if ($token) {
            return $token;
        }

        $lock = Cache::lock($cacheKey . '_lock', self::RENEWAL_LOCK_SECONDS);
        try {
            $lock->block(self::RENEWAL_WAIT_SECONDS);
        } catch (LockTimeoutException) {
            return $this->renewAccessToken($cacheKey);
        }

        try {
            return Cache::get($cacheKey) ?: $this->renewAccessToken($cacheKey);
        } finally {
            $lock->release();
        }
    }

    protected function renewAccessToken(string $cacheKey): string
    {
        // The Google client keeps its own copy of the token and would hand out the used one again.
        $this->client->getCache()->clear();

        $response = $this->client->fetchAccessTokenWithAssertion($this->authHttpClient);
        $token = $response['access_token'] ?? '';
        if ($token === '') {
            throw AuthenticationException::invalidCredentials('Failed to obtain access token from Google.');
        }

        Cache::put($cacheKey, $token, (int) ($response['expires_in'] ?? 3600) - self::TOKEN_EXPIRY_BUFFER);

        return $token;
    }

    protected function fingerprintFromKeyFile(string $keyFile): string
    {
        $contents = @file_get_contents($keyFile);
        if ($contents === false) {
            return substr(hash('sha256', $keyFile), 0, 16);
        }

        $decoded = json_decode($contents, true);
        if (is_array($decoded) && isset($decoded['client_email'])) {
            $seed = $decoded['client_email'] . '|' . ($decoded['private_key_id'] ?? '');
            return substr(hash('sha256', $seed), 0, 16);
        }

        return substr(hash('sha256', $contents), 0, 16);
    }

    protected function resolveKeyFilePath(?string $path): ?string
    {
        if (! $path) {
            return null;
        }

        if (file_exists($path) && \Illuminate\Support\Str::startsWith($path, '/')) {
            return $path;
        }

        $storage = storage_path('app/' . ltrim($path, '/'));
        if (file_exists($storage)) {
            return $storage;
        }

        $base = base_path($path);
        if (file_exists($base)) {
            return $base;
        }

        $real = realpath($path);
        if ($real && file_exists($real)) {
            return $real;
        }

        return $path;
    }


    public function getClient(): Client
    {
        return $this->client;
    }

    public function getBasePath(): string
    {
        return "projects/{$this->projectId}/databases/{$this->databaseId}/documents";
    }

    public function getDatabasePath(): string
    {
        return "projects/{$this->projectId}/databases/{$this->databaseId}";
    }

    public function collection(string $name): Collection
    {
        return new Collection($this, $name);
    }

    public function document(string $collection, string $document): Document
    {
        return new Document($this, $collection, $document);
    }

    /**
     * @throws GuzzleException
     * @throws ApiException
     */
    public function get(string $path)
    {
        try {
            $response = $this->httpClient->get($path);
            
            if ($response->getStatusCode() >= 400) {
                throw ApiException::fromResponse($response, $path);
            }
            
            return json_decode($response->getBody()->getContents(), true);
        } catch (RequestException $e) {
            throw ApiException::fromRequestException($e);
        }
    }

    /**
     * @throws ApiException
     * @throws GuzzleException
     */
    public function post(string $path, array $data)
    {
        try {
            $response = $this->httpClient->post($path, [
                'json' => $data,
            ]);
            
            if ($response->getStatusCode() >= 400) {
                throw ApiException::fromResponse($response, $path);
            }
            
            return json_decode($response->getBody()->getContents(), true);
        } catch (RequestException $e) {
            throw ApiException::fromRequestException($e);
        }
    }

    /**
     * @throws ApiException
     * @throws GuzzleException
     */
    public function patch(string $path, array $data)
    {
        try {
            $response = $this->httpClient->patch($path, [
                'json' => $data,
            ]);
            
            if ($response->getStatusCode() >= 400) {
                throw ApiException::fromResponse($response, $path);
            }
            
            return json_decode($response->getBody()->getContents(), true);
        } catch (RequestException $e) {
            throw ApiException::fromRequestException($e);
        }
    }

    /**
     * @throws ApiException
     * @throws GuzzleException
     */
    public function delete(string $path)
    {
        try {
            $response = $this->httpClient->delete($path);
            
            if ($response->getStatusCode() >= 400) {
                throw ApiException::fromResponse($response, $path);
            }
            
            return json_decode($response->getBody()->getContents(), true);
        } catch (RequestException $e) {
            throw ApiException::fromRequestException($e);
        }
    }

    public function beginTransaction(): Transaction
    {
        return new Transaction($this);
    }

    /**
     * @throws Throwable
     * @throws TransactionException
     */
    public function runTransaction(callable $callback): mixed
    {
        $transaction = $this->beginTransaction();
        
        try {
            $result = $callback($transaction);
            
            if ($transaction->isActive()) {
                $transaction->commit();
            }
            
            return $result;
        } catch (Throwable $e) {
            if ($transaction->isActive()) {
                $transaction->rollback();
            }
            throw $e;
        }
    }

    public function getProjectId()
    {
        return $this->projectId;
    }

    public function getDatabaseId()
    {
        return $this->databaseId;
    }
}
