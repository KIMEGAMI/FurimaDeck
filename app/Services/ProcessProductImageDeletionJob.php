<?php

namespace App\Services;

use RuntimeException;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

class ProcessProductImageDeletionJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $tries = 3;

    /** @param array<int, int> $outboxIds */
    public function __construct(public array $outboxIds)
    {
    }

    /** @return array<int, int> */
    public function backoff(): array
    {
        return [30, 120, 300];
    }

    public function handle(ProductImageDeletionOutbox $outbox): void
    {
        $result = $outbox->process($this->outboxIds);
        if ($result['pending'] === 0) {
            return;
        }

        if (
            $result['attempted'] === ProductImageDeletionOutbox::MAX_BATCH_SIZE
            && $result['deleted'] === $result['attempted']
        ) {
            if (config('queue.default') !== 'sync') {
                $continuation = new self($this->outboxIds);
                if (is_string($this->queue) && $this->queue !== '') {
                    $continuation->onQueue($this->queue);
                }
                $continuation->delay(now()->addSecond());
                dispatch($continuation);
            }

            return;
        }

        if ($result['pending'] > 0) {
            throw new RuntimeException('Some product image deletions remain pending.');
        }
    }
}
