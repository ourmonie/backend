<?php

namespace App\Services\Gateways;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * Monnify REST client (https://api.monnify.com, sandbox.monnify.com).
 *
 * Monnify is a collections rail only: it reserves a permanent virtual account
 * for a member and tells us when money lands on it. It never pays out, so it
 * is deliberately absent from GatewayConfig::PAYOUT_GATEWAYS - a withdrawal
 * can never be routed here.
 *
 * Two things about this provider are not what the prose claims and are
 * handled accordingly:
 *
 *   - Authentication is Basic (apiKey:secretKey) against /api/v1/auth/login,
 *     which returns a bearer token valid for about an hour. There is no
 *     refresh endpoint: on a 401 the token is dropped and fetched again.
 *   - The webhook documentation describes the signature as "SHA-512 of the
 *     payload"; the official sample and every working implementation use
 *     HMAC-SHA512 keyed with the secret key. The HMAC is what is verified,
 *     and only when the gateway is in live mode - the sandbox sends no
 *     signature header at all.
 *
 * Every call signs with the secret key of the environment currently selected
 * in GatewayConfig, so sandbox keys can never sign a live request.
 */
class MonnifyGateway
{
    public const SANDBOX_BASE_URL = 'https://sandbox.monnify.com';

    public const LIVE_BASE_URL = 'https://api.monnify.com';

    /** Monnify reports amounts in naira, unlike Paystack's kobo. */
    public const AMOUNT_SCALE = 1;

    /** Payment states in which the money is ours to keep. */
    private const SETTLED_STATUSES = ['PAID', 'OVERPAID', 'PARTIALLY_PAID'];

    private string $apiKey;

    private string $secret;

    private string $mode;

    private ?string $token = null;

    private int $tokenExpiresAt = 0;

    private function __construct(string $apiKey, string $secret, string $mode)
    {
        $this->apiKey = $apiKey;
        $this->secret = $secret;
        $this->mode = $mode;
    }

    /**
     * Build a client for the configured environment.
     *
     * @throws GatewayException when the gateway is off or has no key saved
     */
    public static function make(): self
    {
        $mode = GatewayConfig::mode(GatewayConfig::MONNIFY);
        $secret = GatewayConfig::secretKey(GatewayConfig::MONNIFY, $mode);
        $apiKey = GatewayConfig::apiKey(GatewayConfig::MONNIFY, $mode);

        if ($secret === null || $apiKey === null) {
            throw new GatewayException('Monnify has no API key pair saved for the selected environment.');
        }

        return new self($apiKey, $secret, $mode);
    }

    public function mode(): string
    {
        return $this->mode;
    }

    public function baseUrl(): string
    {
        return $this->mode === 'live' ? self::LIVE_BASE_URL : self::SANDBOX_BASE_URL;
    }

    /* ---------------------------------------------------------------------- */
    /* Connectivity */
    /* ---------------------------------------------------------------------- */

    /**
     * Proves the saved key pair authenticates and the account can be read.
     *
     * Monnify exposes no balance endpoint - settlement lands directly in the
     * merchant's bank - so the cheapest authenticated read is the transaction
     * search. No balance is reported rather than an invented one.
     *
     * @return array{connected:bool,mode:string,currency:string,balance:?string,recent:int}
     */
    public function checkConnection(): array
    {
        $body = $this->request('GET', '/api/v1/merchant/transactions/search', [], ['page' => 0, 'size' => 1]);

        $rows = $body['content'] ?? ($body['transactions'] ?? []);

        return [
            'connected' => true,
            'mode' => $this->mode,
            'currency' => 'NGN',
            'balance' => null,
            'recent' => is_array($rows) ? count($rows) : 0,
        ];
    }

    /* ---------------------------------------------------------------------- */
    /* Reserved (virtual) accounts */
    /* ---------------------------------------------------------------------- */

    /**
     * Read back a reservation by the reference we minted for it.
     *
     * This is what makes account issuance recoverable: Monnify refuses a
     * second account for the same customer, so if a reservation succeeded
     * but our own write did not, the number is fetched rather than lost.
     *
     * @return array{account_number:string,account_name:?string,bank_name:?string,bank_code:?string,account_reference:string,reservation_reference:?string,status:?string,raw:array}|null
     */
    public function fetchReservedAccount(string $accountReference): ?array
    {
        try {
            $body = $this->request(
                'GET',
                '/api/v2/bank-transfer/reserved-accounts/'.rawurlencode($accountReference)
            );
        } catch (GatewayException $exception) {
            if (! $this->isMissing($exception)) {
                throw $exception;
            }

            try {
                $body = $this->request(
                    'GET',
                    '/api/v1/bank-transfer/reserved-accounts/'.rawurlencode($accountReference)
                );
            } catch (GatewayException $fallback) {
                if ($this->isMissing($fallback)) {
                    return null;
                }

                throw $fallback;
            }
        }

        $account = $this->firstAccount($body);

        if ($account === null || ($account['accountNumber'] ?? null) === null) {
            return null;
        }

        return $this->normaliseReservedAccount($account, $accountReference);
    }

    /**
     * Reserve a permanent virtual account for a member.
     *
     * Monnify issues one account per customer email and refuses a second, so
     * this is only ever called when the wallet does not already carry a
     * Monnify number. Both response shapes are normalised: V1 returns the
     * account at the top of `responseBody`, V2 wraps it in `accounts[]`.
     *
     * @param  array{account_reference:string,account_name:string,email:string,customer_name:string,contract_code:string,bvn?:?string,nin?:?string,preferred_banks?:array<int,string>}  $attributes
     * @return array{account_number:string,account_name:?string,bank_name:?string,bank_code:?string,account_reference:string,reservation_reference:?string,status:?string,raw:array}
     */
    public function createReservedAccount(array $attributes): array
    {
        $payload = [
            'accountReference' => $attributes['account_reference'],
            'accountName' => $attributes['account_name'],
            'currencyCode' => 'NGN',
            'contractCode' => $attributes['contract_code'],
            'customerEmail' => $attributes['email'],
            'customerName' => $attributes['customer_name'],
        ];

        // Regulated categories must supply an identity before an account can
        // accept payments. Either is accepted; both are sent when we hold them.
        if (! empty($attributes['nin'])) {
            $payload['nin'] = $attributes['nin'];
        }

        if (! empty($attributes['bvn'])) {
            $payload['bvn'] = $attributes['bvn'];
        }

        $preferred = array_values(array_filter((array) ($attributes['preferred_banks'] ?? [])));

        if ($preferred !== []) {
            $payload['getAllAvailableBanks'] = false;
            $payload['preferredBanks'] = $preferred;
        }

        // V1 first: it is the shape every Monnify account supports. V2 is the
        // current endpoint and answers where V1 is not routed.
        try {
            $body = $this->request('POST', '/api/v1/bank-transfer/reserved-accounts', $payload);
        } catch (GatewayException $exception) {
            if (! $this->isUnsupported($exception)) {
                throw $exception;
            }

            $body = $this->request('POST', '/api/v2/bank-transfer/reserved-accounts', $payload);
        }

        $account = $this->firstAccount($body);

        if ($account === null || ($account['accountNumber'] ?? null) === null) {
            throw new GatewayException('Monnify did not return an account number for this reservation.');
        }

        return $this->normaliseReservedAccount($account, $attributes['account_reference']);
    }

    /**
     * @param  array<string, mixed>  $account
     * @return array{account_number:string,account_name:?string,bank_name:?string,bank_code:?string,account_reference:string,reservation_reference:?string,status:?string,raw:array}
     */
    private function normaliseReservedAccount(array $account, string $fallbackReference): array
    {
        $bankName = $account['bankName'] ?? null;
        $bankCode = $account['bankCode'] ?? null;

        // V1 returns the bank name as a string and the code beside it; V2
        // returns {code, name} in place of the name.
        if (is_array($bankName)) {
            $bankCode = $bankName['code'] ?? $bankCode;
            $bankName = $bankName['name'] ?? null;
        }

        return [
            'account_number' => (string) $account['accountNumber'],
            'account_name' => $account['accountName'] ?? null,
            'bank_name' => is_string($bankName) && $bankName !== '' ? $bankName : null,
            'bank_code' => is_string($bankCode) && $bankCode !== '' ? $bankCode : null,
            'account_reference' => (string) ($account['accountReference'] ?? $fallbackReference),
            'reservation_reference' => $account['reservationReference'] ?? null,
            'status' => $account['status'] ?? null,
            'raw' => $account,
        ];
    }

    /* ---------------------------------------------------------------------- */
    /* Transactions */
    /* ---------------------------------------------------------------------- */

    /**
     * The authoritative read on a charge - a webhook payload is advisory,
     * this is what actually decides whether money moved.
     *
     * @param  string  $by  paymentReference|transactionReference
     * @return array{status:string,amount:float,reference:string,transaction_reference:string,currency:string,channel:?string,settled:bool,raw:array}
     *
     * @throws GatewayException when the provider cannot be read at all
     */
    public function queryTransaction(string $reference, string $by = 'paymentReference'): array
    {
        $query = [$by => $reference];

        try {
            $body = $this->request('GET', '/api/v2/merchant/transactions/query', [], $query);
        } catch (GatewayException $exception) {
            if (! $this->isUnsupported($exception)) {
                throw $exception;
            }

            $body = $this->request('GET', '/api/v1/merchant/transactions/query', [], $query);
        }

        $status = strtoupper((string) ($body['paymentStatus'] ?? ''));

        return [
            'status' => $status,
            'amount' => round(((float) ($body['amountPaid'] ?? 0)) / self::AMOUNT_SCALE, 2),
            'reference' => (string) ($body['paymentReference'] ?? $reference),
            'transaction_reference' => (string) ($body['transactionReference'] ?? ''),
            'currency' => (string) ($body['currency'] ?? 'NGN'),
            'channel' => $body['paymentMethod'] ?? null,
            'settled' => in_array($status, self::SETTLED_STATUSES, true),
            'raw' => $body,
        ];
    }

    /* ---------------------------------------------------------------------- */
    /* Webhook signature */
    /* ---------------------------------------------------------------------- */

    /**
     * monnify-signature is an HMAC-SHA512 of the raw body keyed with the
     * secret key of the environment that sent it. Compared in constant time
     * against both saved secrets so a sandbox event and a live event each
     * verify against their own.
     */
    public static function verifySignature(string $rawBody, string $signature): bool
    {
        $signature = strtolower(trim($signature));

        if ($signature === '') {
            return false;
        }

        foreach ([null, 'test', 'live'] as $mode) {
            $secret = GatewayConfig::secretKey(GatewayConfig::MONNIFY, $mode);

            if ($secret === null) {
                continue;
            }

            if (hash_equals(hash_hmac('sha512', $rawBody, $secret), $signature)) {
                return true;
            }
        }

        return false;
    }

    /* ---------------------------------------------------------------------- */
    /* Internals */
    /* ---------------------------------------------------------------------- */

    /**
     * The access token, fetched once per client and reused until it is close
     * to expiring. Monnify has no refresh call - the login endpoint is the
     * only way to get a new one.
     */
    private function token(): string
    {
        if ($this->token !== null && $this->tokenExpiresAt > time() + 30) {
            return $this->token;
        }

        $response = $this->send('POST', '/api/v1/auth/login', [
            'apiKey' => $this->apiKey,
            'secretKey' => $this->secret,
        ], [], null);

        $body = $response->json();
        $token = is_array($body) ? ($body['responseBody']['accessToken'] ?? null) : null;

        if (! is_string($token) || $token === '') {
            throw new GatewayException('Monnify rejected the saved API key pair.', $response->status());
        }

        $expiresIn = (int) (is_array($body) ? ($body['responseBody']['expiresIn'] ?? 0) : 0);

        $this->token = $token;
        // An unreadable lifetime is treated as a short one so a malformed
        // response cannot pin a stale token for an hour.
        $this->tokenExpiresAt = time() + ($expiresIn > 0 ? min($expiresIn, 3600) : 300);

        return $token;
    }

    /**
     * @param  array<string, mixed>  $payload
     * @param  array<string, scalar>  $query
     * @return array<string, mixed> the `responseBody` envelope, unwrapped
     *
     * @throws GatewayException on transport failure or a rejected call
     */
    private function request(string $method, string $path, array $payload = [], array $query = []): array
    {
        $attempts = 0;

        while (true) {
            $attempts++;

            $response = $this->send($method, $path, $payload, $query, $this->token());

            // The token expired between requests, or was revoked. One fresh
            // login and one retry; a second failure is a real failure.
            if ($response->status() === 401 && $attempts === 1) {
                $this->token = null;
                $this->tokenExpiresAt = 0;

                continue;
            }

            return $this->unwrap($response);
        }
    }

    /**
     * @param  array<string, mixed>  $payload
     * @param  array<string, scalar>  $query
     */
    private function send(string $method, string $path, array $payload, array $query, ?string $token): Response
    {
        $url = $this->baseUrl().$path;
        $attempts = 0;

        while (true) {
            $attempts++;

            try {
                $pending = Http::acceptJson()->timeout(20);

                $pending = $token === null
                    ? $pending->withBasicAuth($this->apiKey, $this->secret)
                    : $pending->withToken($token);

                return match (strtoupper($method)) {
                    'GET' => $pending->get($url, $query),
                    'POST' => $pending->asJson()->post($url, $payload),
                    default => throw new GatewayException('Unsupported method: '.$method),
                };
            } catch (ConnectionException $exception) {
                if ($attempts >= 2) {
                    throw new GatewayException('Could not reach Monnify: '.$exception->getMessage(), 0, $exception);
                }

                usleep(400_000);
            }
        }
    }

    /**
     * Monnify answers with `requestSuccessful` / `responseMessage` around a
     * `responseBody`, and reports failures both as an HTTP status and inside
     * a 200 body - so both are read before anything is trusted.
     *
     * @return array<string, mixed>
     */
    private function unwrap(Response $response): array
    {
        $body = $response->json();

        if (! is_array($body)) {
            throw new GatewayException('Monnify returned an unreadable response.', $response->status());
        }

        $successful = ($body['requestSuccessful'] ?? false) === true;

        if ($response->failed() || ! $successful) {
            $message = trim((string) ($body['responseMessage'] ?? ''));

            throw new GatewayException(
                $message !== '' ? $message : 'Monnify rejected the request.',
                $response->status()
            );
        }

        $responseBody = $body['responseBody'] ?? [];

        return is_array($responseBody) ? $responseBody : [];
    }

    /** A path Monnify does not route - the signal to try the other version. */
    private function isUnsupported(GatewayException $exception): bool
    {
        return in_array($exception->getCode(), [404, 405, 501], true);
    }

    /** The resource itself is not there, which is a legitimate answer. */
    private function isMissing(GatewayException $exception): bool
    {
        return in_array($exception->getCode(), [404, 405], true);
    }

    /**
     * V1 puts the account at the top of `responseBody`; V2 wraps it in
     * `accounts[]`. Both are read so a provider-side version change cannot
     * silently stop account issuance.
     *
     * @param  array<string, mixed>  $body
     * @return array<string, mixed>|null
     */
    private function firstAccount(array $body): ?array
    {
        if (isset($body['accounts']) && is_array($body['accounts']) && $body['accounts'] !== []) {
            $first = reset($body['accounts']);

            return is_array($first) ? $first : null;
        }

        if (isset($body['accountNumber'])) {
            return $body;
        }

        return null;
    }
}
