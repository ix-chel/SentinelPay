<?php

namespace App\Console\Commands;

use App\Services\TransactionNotificationOutbox;
use Illuminate\Console\Command;

class PublishTransactionNotifications extends Command
{
    protected $signature = 'notifications:publish {--limit=100 : Maximum events to publish per run}';

    protected $description = 'Publish due transfer notifications from the PostgreSQL outbox';

    public function handle(TransactionNotificationOutbox $outbox): int
    {
        $limit = filter_var($this->option('limit'), FILTER_VALIDATE_INT, [
            'options' => ['min_range' => 1, 'max_range' => 1000],
        ]);

        if ($limit === false) {
            $this->error('The limit must be an integer between 1 and 1000.');

            return self::INVALID;
        }

        $published = 0;
        while ($published < $limit) {
            $result = $outbox->publishNext();
            if ($result === false) {
                $this->error("Published {$published} notification(s). The failed event is scheduled for retry.");

                return self::FAILURE;
            }
            if ($result === null) {
                break;
            }
            $published++;
        }

        $this->info("Published {$published} notification(s).");

        return self::SUCCESS;
    }
}
