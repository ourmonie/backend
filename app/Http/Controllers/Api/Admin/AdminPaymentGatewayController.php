<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Models\Member;
use App\Models\PaymentEvent;
use App\Services\Auditor;
use App\Services\DedicatedAccountService;
use App\Services\Gateways\FlutterwaveGateway;
use App\Services\Gateways\GatewayConfig;
use App\Services\Gateways\GatewayException;
use App\Services\Gateways\MonnifyGateway;
use App\Services\Gateways\PaystackGateway;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/**
 * The Payments screen's API surface (PRD 21).
 *
 * Reads only readiness and masked hints - no endpoint here returns a secret,
 * and none accepts one either: keys are saved through the ordinary settings
 * group so they pass the same validation and the same masking on the way out.
 *
 * The two actions are:
 *   - test a gateway: call the provider with the saved key and report back
 *   - assign account: issue a member their dedicated number on demand
 * plus the paged read of what the gateways have posted to the webhooks.
 */
class AdminPaymentGatewayController extends Controller
{
    /** Page sizes the event log accepts. Ten is the screen's own default. */
    private const DEFAULT_PER_PAGE = 10;

    private const MIN_PER_PAGE = 5;

    private const MAX_PER_PAGE = 50;

    public function __construct(private readonly DedicatedAccountService $accounts) {}

    /**
     * Everything the Payments screen needs in one round trip: which gateways
     * exist, which is live, which environment each is pointed at, and where
     * the webhook must be registered.
     */
    public function index(): JsonResponse
    {
        return response()->json([
            'gateways' => GatewayConfig::status(),
            'active_gateway' => GatewayConfig::activeGateway(),
            'webhooks' => [
                'paystack' => [
                    'url' => route('webhooks.paystack'),
                    'event' => 'charge.success',
                ],
                'flutterwave' => [
                    'url' => route('webhooks.flutterwave'),
                    'event' => 'charge.completed',
                ],
                'monnify' => [
                    'url' => route('webhooks.monnify'),
                    'event' => 'SUCCESSFUL_TRANSACTION',
                ],
            ],
        ]);
    }

    /**
     * The provider event log, paged.
     *
     * It lives on its own screen rather than under the Payments settings
     * panel because it is a record of what arrived, not configuration: an
     * operator opens it to answer "did that webhook land?", and a list that
     * grows without bound has to be able to walk backwards through it. The
     * page size defaults to ten - enough to read a burst of traffic at a
     * glance without turning the screen into a wall of rows.
     *
     * Only the same four columns the settings screen used to show are
     * returned: the stored payload itself is never serialized, so nothing a
     * gateway posted about a payer can leave through this endpoint.
     */
    public function events(Request $request): JsonResponse
    {
        $perPage = min(self::MAX_PER_PAGE, max(self::MIN_PER_PAGE, (int) $request->input('per_page', self::DEFAULT_PER_PAGE)));

        $page = PaymentEvent::query()
            ->orderByDesc('id')
            ->paginate($perPage)
            ->withQueryString();

        return response()->json([
            'events' => $page->getCollection()->map(fn (PaymentEvent $event) => $this->row($event))->values()->all(),
            'meta' => [
                'current_page' => $page->currentPage(),
                'last_page' => $page->lastPage(),
                'per_page' => $page->perPage(),
                'total' => $page->total(),
            ],
        ]);
    }

    /**
     * Prove a saved key pair authenticates before the admin flips it live.
     * Runs against whichever environment is currently selected.
     */
    public function test(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'gateway' => ['required', 'string', 'in:paystack,flutterwave,monnify'],
        ]);

        $gateway = $validated['gateway'];

        if (! GatewayConfig::enabled($gateway)) {
            // Testing a disabled gateway is legitimate - it is exactly what
            // you do before enabling it - so this is not an error, just a
            // note that nothing is switched on yet.
        }

        try {
            $result = match ($gateway) {
                GatewayConfig::PAYSTACK => PaystackGateway::make()->checkConnection(),
                GatewayConfig::MONNIFY => MonnifyGateway::make()->checkConnection(),
                default => FlutterwaveGateway::make()->checkConnection(),
            };
        } catch (GatewayException $exception) {
            Log::warning('Gateway connectivity test failed.', [
                'gateway' => $gateway,
                'error' => $exception->getMessage(),
            ]);

            return response()->json([
                'connected' => false,
                'gateway' => $gateway,
                'mode' => GatewayConfig::mode($gateway),
                'message' => $exception->getMessage(),
            ], 422);
        }

        Auditor::record(
            'gateway.tested',
            'gateway',
            sprintf('%s %s keys verified', $gateway, $result['mode']),
            [],
            ['gateway' => $gateway, 'mode' => $result['mode']],
            null,
        );

        return response()->json(array_merge($result, [
            'gateway' => $gateway,
            'message' => sprintf(
                '%s %s keys authenticate.%s',
                GatewayConfig::label($gateway),
                $result['mode'],
                // Monnify settles straight to the bank and publishes no
                // balance, so one is never invented for it.
                array_key_exists('balance', $result) && $result['balance'] !== null
                    ? sprintf(' Balance: ₦%s %s.', $result['balance'], $result['currency'])
                    : ''
            ),
        ]));
    }

    /**
     * Issue (or reissue) a member's dedicated account number.
     *
     * Offered per member in the admin portal so an assignment that failed at
     * registration - no gateway configured yet, provider outage - can be
     * retried without the member doing anything.
     */
    public function assignAccount(Request $request, int $memberId): JsonResponse
    {
        $validated = $request->validate([
            'force' => ['sometimes', 'boolean'],
        ]);

        $member = Member::with(['user', 'wallet'])->findOrFail($memberId);

        if (GatewayConfig::activeGateway() === null) {
            return response()->json([
                'message' => 'No payment gateway is active with a saved key. Configure one on the Payments screen first.',
            ], 422);
        }

        $wallet = $this->accounts->assign($member, (bool) ($validated['force'] ?? false));

        $pending = ($wallet?->meta['assignment_pending'] ?? false) === true;

        return response()->json([
            'message' => $pending
                ? ($wallet->meta['assignment_note'] ?? 'The provider is still assigning this number.')
                : 'Account number assigned.',
            'account_number' => $wallet?->account_number,
            'account_name' => $wallet?->account_name,
            'bank_name' => $wallet?->bank_name,
            'provider' => $wallet?->provider,
            'status' => $wallet?->status,
            'pending' => $pending,
        ], $pending ? 202 : 200);
    }

    /* ---------------------------------------------------------------------- */

    /**
     * One event as the event log shows it.
     *
     * Deliberately narrow: id, type, provider, reference, status, error and
     * the two timestamps. `payload` - whatever the gateway actually posted -
     * stays on the server.
     */
    private function row(PaymentEvent $event): array
    {
        return [
            'id' => $event->id,
            'type' => $event->event_type,
            'provider' => $event->provider,
            'reference' => $event->reference,
            'status' => $event->status,
            'error' => $event->error,
            'received_at' => optional($event->created_at)->toIso8601String(),
            'processed_at' => optional($event->processed_at)->toIso8601String(),
        ];
    }
}
