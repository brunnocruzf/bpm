<?php

namespace App\PublicApi;

use App\Backup\RuntimeState;
use App\Models\WebhookDelivery;
use App\Models\WebhookSubscription;
use App\Settings\SecretStore;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Throwable;

final class WebhookSender
{
    private const DELAYS = [30, 120, 600, 1800];

    public function __construct(
        private readonly WebhookTarget $target,
        private readonly SecretStore $secrets,
        private readonly RuntimeState $runtime,
    ) {}

    public function run(int $limit = 10): void
    {
        if ($this->runtime->holdsIntegrations()) {
            return;
        }
        $due = WebhookDelivery::whereIn('status', ['pending', 'sending'])->where('available_at', '<=', now());
        (clone $due)->where('attempts', '>', count(self::DELAYS))->update(['status' => 'dead', 'lease' => null]);
        $ids = $due->orderBy('available_at')->orderBy('id')->limit($limit)->pluck('id');
        foreach ($ids as $id) {
            $delivery = $this->claim($id);
            if ($delivery) {
                $this->send($delivery);
            }
        }
    }

    private function claim(string $id): ?WebhookDelivery
    {
        return DB::transaction(function () use ($id) {
            $delivery = WebhookDelivery::whereKey($id)->lockForUpdate()->first();
            if (! $delivery || ! in_array($delivery->status, ['pending', 'sending'], true)
                || $delivery->available_at->isFuture() || $delivery->attempts > count(self::DELAYS)) {
                return null;
            }
            $delivery->update([
                'status' => 'sending',
                'lease' => (string) Str::uuid(),
                'attempts' => $delivery->attempts + 1,
                'available_at' => now()->addMinutes(2),
            ]);

            return $delivery;
        });
    }

    private function send(WebhookDelivery $delivery): void
    {
        $subscription = WebhookSubscription::find($delivery->subscription_id);
        $status = null;
        $eligible = $subscription && $subscription->enabled && $subscription->url === $delivery->destination
            && in_array($delivery->event, $subscription->events, true)
            && in_array($delivery->catalog_id, $subscription->flow_ids, true);
        if ($eligible && extension_loaded('curl')) {
            try {
                $pin = $this->target->resolve($delivery->destination);
                $secret = $this->secrets->get($subscription->secret_ref);
                if ($secret !== null) {
                    $timestamp = (string) now()->timestamp;
                    $response = Http::withOptions([
                        'allow_redirects' => false,
                        'proxy' => '',
                        'curl' => [CURLOPT_RESOLVE => [$pin]],
                        'progress' => static function (int $total, int $downloaded): void {
                            if ($total > 65536 || $downloaded > 65536) {
                                throw new \RuntimeException('Resposta acima do limite.');
                            }
                        },
                    ])->connectTimeout(3)->timeout(8)->withHeaders([
                        'X-BPM-Delivery' => $delivery->id,
                        'X-BPM-Timestamp' => $timestamp,
                        'X-BPM-Signature' => 'sha256='.hash_hmac('sha256', $timestamp.'.'.$delivery->body, $secret),
                    ])->withBody($delivery->body, 'application/json')->post($delivery->destination);
                    $status = $response->status();
                }
            } catch (Throwable) {
                // Respostas e exceções de destino podem conter URLs ou dados do consumidor.
                $status = null;
            }
        }

        $delay = self::DELAYS[$delivery->attempts - 1] ?? null;
        $state = match (true) {
            $status !== null && $status >= 200 && $status < 300 => 'delivered',
            ! $eligible || $delay === null => 'dead',
            default => 'pending',
        };
        WebhookDelivery::whereKey($delivery->id)->where('lease', $delivery->lease)->update([
            'status' => $state,
            'http_status' => $status,
            'lease' => null,
            'available_at' => now()->addSeconds($state === 'pending' ? $delay : 0),
        ]);
    }
}
