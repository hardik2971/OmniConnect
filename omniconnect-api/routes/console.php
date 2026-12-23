<?php

use App\Models\CommentEvent;
use Illuminate\Support\Facades\Schedule;

/*
| Scheduled tasks. Run with `php artisan schedule:work` (dev) or a cron calling `schedule:run` every minute.
| Keep each module's entries inside its own section.
*/

// ── Inbox & messaging ─────────────────────────────────────────────
Schedule::command('inbox:expire-windows')->everyMinute()->withoutOverlapping()->runInBackground();
Schedule::command('inbox:auto-resolve')->everyFifteenMinutes()->withoutOverlapping();
Schedule::command('ai:prune-logs')->dailyAt('03:30')->withoutOverlapping();
// Email channel: read new mail of each connected mailbox (queued, one job per mailbox)
Schedule::command('email:poll')->everyTwoMinutes()->withoutOverlapping();
Schedule::command('model:prune', ['--model' => [CommentEvent::class]])->dailyAt('03:40')->withoutOverlapping(); // Comment to DM activity, 90 days

// ── Growth, commerce & reporting ──────────────────────────────────
// Campaigns, drips & sequences
Schedule::command('campaigns:dispatch-scheduled')->everyMinute()->withoutOverlapping();
Schedule::command('campaigns:retry-failed')->everyFiveMinutes()->withoutOverlapping();
Schedule::command('campaigns:continue-fallbacks')->everyMinute()->withoutOverlapping();
Schedule::command('campaigns:reap-stuck')->everyFifteenMinutes()->withoutOverlapping();
Schedule::command('drips:reconcile')->everyFifteenMinutes()->withoutOverlapping();
Schedule::command('social:publish-scheduled')->everyMinute()->withoutOverlapping();
// Meta Instant Form leads (backstop for the leadgen webhook)
Schedule::command('ads:sync-leads')->everyThirtyMinutes()->withoutOverlapping();
Schedule::command('voice:run-campaigns')->everyMinute()->withoutOverlapping();
// Chatbot runtime (delayed jobs are primary; these are durable backstops + inactivity timers)
Schedule::command('bot:process-delays')->everyFifteenSeconds()->withoutOverlapping();
Schedule::command('bot:process-timers')->everyMinute()->withoutOverlapping();
// Payments & orders
Schedule::command('payments:reconcile-razorpay')->everyMinute()->withoutOverlapping();
Schedule::command('payments:reconcile-creem')->everyMinute()->withoutOverlapping();
Schedule::command('orders:flush-gated-checkouts')->everyMinute()->withoutOverlapping();
// Shopify
Schedule::command('shopify:retention')->twiceDaily(3, 15)->withoutOverlapping();
Schedule::command('shopify:sync-products')->dailyAt('02:30')->withoutOverlapping();
// Subscriptions & landing notifications
Schedule::command('subscriptions:apply-creem-switches')->everyFiveMinutes()->withoutOverlapping();
Schedule::command('subscriptions:apply-shopify-cancels')->everyFiveMinutes()->withoutOverlapping();
Schedule::command('landing:prune-devices')->twiceDaily(3, 15)->withoutOverlapping();
// Scheduled email reports (inbox, WhatsApp calls, account)
Schedule::command('analytics:dispatch-due-reports')->everyMinute()->withoutOverlapping();

// ── Public demo ───────────────────────────────────────────────────
// Off unless DEMO_RESET_EMAIL is set: keeps a live demo's sample data recent (fresh dates, no due campaigns).
if ($demoEmail = config('services.demo.reset_email')) {
    Schedule::command('omniconnect:demo-data', ['--reset', '--email' => $demoEmail])->dailyAt('04:00')->withoutOverlapping();
}
