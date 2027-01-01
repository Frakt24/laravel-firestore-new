<?php

namespace Frakt24\LaravelFirestore\Tests;

use Frakt24\LaravelFirestore\Exceptions\AuthenticationException;
use Frakt24\LaravelFirestore\Firestore;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Psr7\Response;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository;
use Illuminate\Container\Container;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Facade;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\RequestInterface;

class FirestoreAccessTokenTest extends TestCase
{
    private const string FIRESTORE_HOST = 'firestore.googleapis.com';

    private static string $privateKey = '';

    private array $keyFiles = [];

    private array $sentAuthorizations = [];

    private int $issuedTokens = 0;

    private bool $isGoogleAnsweringWithoutToken = false;

    public static function setUpBeforeClass(): void
    {
        openssl_pkey_export(openssl_pkey_new(['private_key_bits' => 3072]), self::$privateKey);
    }

    protected function setUp(): void
    {
        $container = new Container();
        $container->instance('cache', new Repository(new ArrayStore()));
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication($container);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        Facade::clearResolvedInstances();
        array_map('unlink', $this->keyFiles);
    }

    public function testGet_clientOutlivesItsToken_sendsARenewedToken(): void
    {
        $firestore = $this->firestore();
        $firestore->get('users/1');

        Carbon::setTestNow(Carbon::now()->addMinutes(61));
        $firestore->get('users/1');

        $this->assertSame(['Bearer token-1', 'Bearer token-2'], $this->sentAuthorizations);
    }

    public function testGet_clientStartsWithAnAlmostExpiredCachedToken_renewsItBeforeItExpires(): void
    {
        $this->firestore()->get('users/1');

        Carbon::setTestNow(Carbon::now()->addMinutes(57));
        $lateFirestore = $this->firestore();
        $lateFirestore->get('users/1');

        Carbon::setTestNow(Carbon::now()->addMinutes(2));
        $lateFirestore->get('users/1');

        $this->assertSame(['Bearer token-1', 'Bearer token-1', 'Bearer token-2'], $this->sentAuthorizations);
    }

    public function testGet_tokenStillValid_reusesItAcrossClients(): void
    {
        $this->firestore()->get('users/1');
        $this->firestore()->get('users/1');

        $this->assertSame(1, $this->issuedTokens);
    }

    public function testGet_twoServiceAccountsInOneProject_keepTheirOwnTokens(): void
    {
        $this->firestore('first@example.invalid')->get('users/1');
        $this->firestore('second@example.invalid')->get('users/1');

        $this->assertSame(['Bearer token-1', 'Bearer token-2'], $this->sentAuthorizations);
    }

    public function testGet_renewalAnswersWithoutToken_throwsInsteadOfSendingTheExpiredOne(): void
    {
        $firestore = $this->firestore();
        $firestore->get('users/1');

        Carbon::setTestNow(Carbon::now()->addMinutes(61));
        $this->isGoogleAnsweringWithoutToken = true;

        try {
            $firestore->get('users/1');
            $this->fail('Expected an authentication error');
        } catch (AuthenticationException) {
            $this->assertSame(['Bearer token-1'], $this->sentAuthorizations);
        }
    }

    public function testGet_renewalLockHeldByAStuckProcess_fetchesItsOwnToken(): void
    {
        Cache::swap(new Repository(new class extends ArrayStore {
            public function lock($name, $seconds = 0, $owner = null)
            {
                parent::lock($name, 60)->get();

                return parent::lock($name, $seconds, $owner);
            }
        }));

        $this->firestore()->get('users/1');

        $this->assertSame(['Bearer token-1'], $this->sentAuthorizations);
    }

    private function firestore(string $clientEmail = 'first@example.invalid'): Firestore
    {
        $keyFile = tempnam(sys_get_temp_dir(), 'firestore-key-');
        $this->keyFiles[] = $keyFile;
        file_put_contents($keyFile, json_encode([
            'type' => 'service_account',
            'client_id' => '1',
            'client_email' => $clientEmail,
            'private_key_id' => 'key-1',
            'private_key' => self::$privateKey,
        ]));

        return new Firestore(['project_id' => 'demo', 'key_file_path' => $keyFile], $this->respond(...));
    }

    private function respond(RequestInterface $request): PromiseInterface
    {
        if ($request->getUri()->getHost() === self::FIRESTORE_HOST) {
            $this->sentAuthorizations[] = $request->getHeaderLine('Authorization');

            return Create::promiseFor(new Response(200, [], '{}'));
        }

        if ($this->isGoogleAnsweringWithoutToken) {
            return Create::promiseFor(new Response(200, ['Content-Type' => 'application/json'], '{}'));
        }

        $this->issuedTokens++;

        return Create::promiseFor(new Response(200, ['Content-Type' => 'application/json'], json_encode([
            'access_token' => "token-{$this->issuedTokens}",
            'expires_in' => 3600,
            'token_type' => 'Bearer',
        ])));
    }
}
