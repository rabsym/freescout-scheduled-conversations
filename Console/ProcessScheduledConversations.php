<?php

/**
 * Process Scheduled Conversations Command
 *
 * Artisan command: scheduledconversations:process
 *
 * Fetches all pending scheduled conversations (next_run_at <= now, status = active)
 * and creates the corresponding FreeScout conversations/threads.
 *
 * DESTINATION TYPE BEHAVIOUR:
 *
 * - internal: Creates a conversation with Thread::TYPE_CUSTOMER so it appears as an
 *   incoming (white) thread. No SMTP email is sent — FreeScout does not send emails
 *   for customer-originated threads. The mailbox email is used as the customer.
 *   Built manually (replicating FetchEmails flow) so that thread 'to' and 'from'
 *   are saved BEFORE hooks fire — ensuring Workflow conditions on those fields work.
 *   Notifications fired via CustomerCreatedConversation event + Subscription::processEvents()
 *   because TerminateHandler middleware does not run in console context.
 *
 * - customer: Creates an outgoing (blue) conversation via SMTP to the selected
 *   FreeScout customer. Marked as STATUS_CLOSED since no action is expected.
 *
 * - email: Same as customer but recipient is a free-form email address.
 *   Existing customer is reused if found; otherwise a new one is created.
 *
 * MISSED EXECUTION HANDLING:
 * - If next_run_at is more than 120 minutes in the past, execution is considered missed.
 * - catch_up_mode = skip: skips execution, advances next_run_at to next future cycle.
 * - catch_up_mode = catch_up_last: executes even if delayed.
 * - FREQUENCY_ONCE always executes regardless of delay.
 *
 * PRE-FLIGHT VALIDATION:
 * - previewNextRun() is called before executeScheduledConversation() to validate
 *   frequency_config. If config is invalid, execution is skipped and the error is
 *   logged to scheduled_conversation_logs. This prevents the pattern of a conversation
 *   being created successfully but next_run_at failing to update (infinite loop).
 *
 * MONTHLY DAY HANDLING:
 * - If the configured day (e.g. 31) does not exist in the target month, the last
 *   available day of that month is used. The original configured day is always used
 *   for subsequent calculations, so months with 31 days will execute on the 31st.
 *
 * @package Modules\ScheduledConversations
 * @author  Raimundo Alba
 */

namespace Modules\ScheduledConversations\Console;

use Illuminate\Console\Command;
use Modules\ScheduledConversations\Entities\ScheduledConversation;
use Modules\ScheduledConversations\Entities\ScheduledConversationLog;
use App\Conversation;
use App\Thread;
use App\Customer;
use App\Subscription;
use Carbon\Carbon;

class ProcessScheduledConversations extends Command
{
    protected $signature = 'scheduledconversations:process';
    protected $description = 'Process pending scheduled conversations and create FreeScout conversations';

    public function __construct()
    {
        parent::__construct();
    }

    /**
     * Main handler — fetches pending scheduled conversations and processes each one.
     */
    public function handle()
    {
        $maxPerCycle = config('scheduledconversations.max_per_cycle', 100);

        $pending = ScheduledConversation::pending()
            ->limit($maxPerCycle)
            ->get();

        $processedCount = 0;
        $successCount   = 0;
        $failedCount    = 0;

        foreach ($pending as $scheduled) {
            // If past end_date, mark as expired and skip
            if ($scheduled->end_date && now() > $scheduled->end_date) {
                $scheduled->status      = ScheduledConversation::STATUS_EXPIRED;
                $scheduled->next_run_at = null;
                $scheduled->save();
                continue;
            }

            // Skip if start_date has not been reached yet
            if (!$scheduled->isInValidDateRange()) {
                continue;
            }

            // Check if this execution is considered "missed" (more than 120 minutes late).
            // For FREQUENCY_ONCE: always execute regardless of delay — there is only one chance.
            // For recurring types: apply catch_up_mode logic.
            $minutesLate = now()->diffInMinutes($scheduled->next_run_at);

            if ($minutesLate > 120 && $scheduled->frequency_type !== ScheduledConversation::FREQUENCY_ONCE) {
                if ($scheduled->catch_up_mode === ScheduledConversation::CATCHUP_SKIP) {
                    // Skip this missed execution and advance next_run_at to the next future cycle
                    $this->info("Skipping missed execution for scheduled conversation #{$scheduled->id} ({$minutesLate} minutes late)");
                    $this->calculateNextRun($scheduled);
                    $processedCount++;
                    continue;
                }
                // CATCHUP_LAST: execute even if delayed, then calculate next run normally
                $this->info("Executing delayed scheduled conversation #{$scheduled->id} ({$minutesLate} minutes late)");
            }

            // PRE-FLIGHT CHECK: verify calculateNextRun will succeed before executing.
            // If frequency_config is corrupt (e.g. invalid day_of_week), we must not create
            // the conversation — log the error, advance next_run_at, and skip execution.
            // This prevents the pattern: conversation created OK + calculateNextRun fails.
            try {
                $nextRun = $this->previewNextRun($scheduled);
            } catch (\Throwable $e) {
                $this->error("Invalid frequency_config for #{$scheduled->id}: " . $e->getMessage());

                ScheduledConversationLog::create([
                    'scheduled_conversation_id' => $scheduled->id,
                    'conversation_id'           => null,
                    'executed_at'               => now(),
                    'status'                    => ScheduledConversationLog::STATUS_FAILED,
                    'recipient_email'           => null,
                    'error_message'             => 'Invalid frequency_config — execution skipped: ' . $e->getMessage(),
                    'created_at'                => now(),
                ]);

                // Force advance next_run_at based on frequency to prevent infinite loop
                switch ($scheduled->frequency_type) {
                    case ScheduledConversation::FREQUENCY_DAILY:
                        $scheduled->next_run_at = Carbon::now()->addDay();
                        break;
                    case ScheduledConversation::FREQUENCY_WEEKLY:
                        $scheduled->next_run_at = Carbon::now()->addWeek();
                        break;
                    case ScheduledConversation::FREQUENCY_MONTHLY:
                    case ScheduledConversation::FREQUENCY_MONTHLY_ORDINAL:
                        $scheduled->next_run_at = Carbon::now()->addMonth();
                        break;
                    case ScheduledConversation::FREQUENCY_YEARLY:
                        $scheduled->next_run_at = Carbon::now()->addYear();
                        break;
                    default:
                        $scheduled->next_run_at = Carbon::now()->addDay();
                        break;
                }
                $scheduled->save();
                $failedCount++;
                $processedCount++;
                continue;
            }

            // frequency_config is valid — proceed with execution
            $result = $this->executeScheduledConversation($scheduled);

            if ($result) {
                $successCount++;
            } else {
                $failedCount++;
            }

            // Calculate next run (safe — already validated above)
            $this->calculateNextRun($scheduled);

            // CIRCUIT BREAKER: detect execution loops caused by unhandled errors.
            // If this conversation has been executed 3 or more times in the last 60 minutes,
            // auto-pause it AFTER the current execution completes — the user receives the
            // current message but no further executions will occur until manually reactivated.
            $recentExecutions = ScheduledConversationLog::where('scheduled_conversation_id', $scheduled->id)
                ->where('executed_at', '>=', now()->subMinutes(60))
                ->count();

            if ($recentExecutions >= 3) {
                $scheduled->status = ScheduledConversation::STATUS_PAUSED;
                $scheduled->save();

                ScheduledConversationLog::create([
                    'scheduled_conversation_id' => $scheduled->id,
                    'conversation_id'           => null,
                    'executed_at'               => now(),
                    'status'                    => ScheduledConversationLog::STATUS_FAILED,
                    'recipient_email'           => null,
                    'error_message'             => "Auto-paused: execution loop detected ({$recentExecutions} executions in the last 60 minutes). Please review the configuration and reactivate manually.",
                    'created_at'               => now(),
                ]);

                $this->error("Auto-paused scheduled conversation #{$scheduled->id}: execution loop detected ({$recentExecutions} executions in 60 minutes)");
            }

            $processedCount++;
        }

        if ($processedCount > 0) {
            $this->info("Processed {$processedCount} scheduled conversations: {$successCount} success, {$failedCount} failed");
        }

        return 0;
    }

    /**
     * Execute a single scheduled conversation by creating a FreeScout conversation.
     *
     * DESTINATION TYPES:
     *
     * - internal: Creates a conversation in the mailbox that appears as an incoming message
     *   (white thread, TYPE_CUSTOMER). No SMTP email is sent — FreeScout does not send emails
     *   for TYPE_CUSTOMER threads. The conversation customer is the mailbox email itself.
     *   Built manually (replicating FetchEmails flow) so that thread 'to' and 'from' fields
     *   are saved BEFORE hooks fire — ensuring Workflow conditions on those fields work correctly.
     *
     * - customer: Creates a conversation sent to a FreeScout customer via SMTP (TYPE_MESSAGE).
     *   Conversation is marked as CLOSED since it was sent automatically with no action needed.
     *
     * - email: Same as customer but the recipient is a free-form email address.
     *   If the email already exists as a FreeScout customer, that customer is reused.
     *   Otherwise a new customer is created automatically.
     */
    protected function executeScheduledConversation($scheduled)
    {
        $recipientEmail = null;

        try {
            $recipientEmail = $this->getRecipientEmail($scheduled);
            $customer       = $this->getCustomer($scheduled);

            $isInternal = ($scheduled->destination_type === ScheduledConversation::DESTINATION_INTERNAL);

            $subject = $this->replaceVariables($scheduled->subject, $scheduled);
            $body    = \Helper::purifyHtml($this->replaceVariables($scheduled->body, $scheduled, true));

            // Build conversation data (used only for email/customer destination types).
            // For internal we build the conversation manually — see below.
            $conversationData = [
                'type'               => Conversation::TYPE_EMAIL,
                'status'             => Conversation::STATUS_CLOSED,
                'state'              => Conversation::STATE_PUBLISHED,
                'subject'            => $subject,
                'mailbox_id'         => $scheduled->mailbox_id,
                'created_by_user_id' => $scheduled->user_id,
                'source_via'         => Conversation::PERSON_USER,
                'source_type'        => Conversation::SOURCE_TYPE_API,
                'user_id'            => null,
                'imported'           => false,
            ];

            // Build conversation and thread.
            //
            // For INTERNAL destinations we build the conversation and thread manually,
            // replicating the FetchEmails flow exactly. This is necessary because
            // Conversation::create() fires the 'conversation.created_by_customer' Eventy
            // hook (which triggers Workflows) BEFORE we can set the thread's 'to' and 'from'
            // fields — causing workflow conditions that check those fields to always fail.
            // By building manually we set 'to' and 'from' on the thread BEFORE firing any
            // hooks, so Workflows evaluates the conversation with complete data.
            //
            // For EMAIL/CUSTOMER destinations we continue using Conversation::create() which
            // handles SMTP sending and all related logic.
            if ($isInternal) {
                $mailboxEmail = $scheduled->mailbox->email;

                // 1. Build and save conversation
                $conversation = new Conversation();
                $conversation->type                   = Conversation::TYPE_EMAIL;
                $conversation->state                  = Conversation::STATE_PUBLISHED;
                $conversation->status                 = Conversation::STATUS_ACTIVE;
                $conversation->subject                = $subject;
                $conversation->mailbox_id             = $scheduled->mailbox_id;
                $conversation->customer_id            = $customer->id;
                $conversation->created_by_customer_id = $customer->id;
                $conversation->source_via             = Conversation::PERSON_CUSTOMER;
                $conversation->source_type            = Conversation::SOURCE_TYPE_API;
                $conversation->customer_email         = $mailboxEmail;
                $conversation->last_reply_at          = now();
                $conversation->last_reply_from        = Conversation::PERSON_CUSTOMER;
                $conversation->setPreview($body);
                $conversation->updateFolder();
                $conversation->save();

                // 2. Build and save thread with 'to' and 'from' already set —
                //    this must happen BEFORE firing any hooks so that workflow
                //    conditions on 'to' / 'from' find the correct values.
                $thread = new Thread();
                $thread->conversation_id        = $conversation->id;
                $thread->type                   = Thread::TYPE_CUSTOMER;
                $thread->status                 = $conversation->status;
                $thread->state                  = Thread::STATE_PUBLISHED;
                $thread->body                   = $body;
                $thread->from                   = $mailboxEmail;
                $thread->setTo([$mailboxEmail]);
                $thread->source_via             = Thread::PERSON_CUSTOMER;
                $thread->source_type            = Thread::SOURCE_TYPE_API;
                $thread->customer_id            = $customer->id;
                $thread->created_by_customer_id = $customer->id;
                $thread->first                  = true;
                $thread->save();

                // 3. Fire hooks — Workflows evaluates here, with 'to' and 'from' already in DB.
                //    Mirrors FetchEmails.php saveCustomerThread() exactly.
                $conversation = \Eventy::filter('conversation.created_by_customer', $conversation, $thread, $customer);
                $conversation->save();
                $conversation->mailbox->updateFoldersCounters();

                event(new \App\Events\CustomerCreatedConversation($conversation, $thread));
                \Eventy::action('conversation.created_by_customer', $conversation, $thread, $customer);

                // In console context TerminateHandler middleware does not run, so we must
                // call Subscription::processEvents() explicitly to dispatch notification jobs.
                Subscription::processEvents();

            } else {
                $threadData = [
                    'type'               => Thread::TYPE_MESSAGE,
                    'body'               => $body,
                    'user_id'            => $scheduled->user_id,
                    'created_by_user_id' => $scheduled->user_id,
                    'source_via'         => Conversation::PERSON_USER,
                    'source_type'        => Conversation::SOURCE_TYPE_API,
                ];
                if ($recipientEmail) {
                    $threadData['to'] = json_encode([['email' => $recipientEmail]]);
                }

                // FreeScout's Conversation::create() returns an array:
                // ['conversation' => Conversation, 'thread' => Thread]
                // It does NOT return the Eloquent model directly.
                $result = Conversation::create($conversationData, [$threadData], $customer);

                if (!$result || empty($result['conversation'])) {
                    throw new \Exception('Conversation::create() returned no conversation.');
                }

                $conversation = $result['conversation'];
                $thread       = $result['thread'];
            }

            // Log successful execution
            ScheduledConversationLog::create([
                'scheduled_conversation_id' => $scheduled->id,
                'conversation_id'           => $conversation->id,
                'executed_at'               => now(),
                'status'                    => ScheduledConversationLog::STATUS_SUCCESS,
                'recipient_email'           => $recipientEmail,
                'created_at'               => now(),
            ]);

            $scheduled->last_run_at = now();
            $scheduled->run_count++;
            $scheduled->save();

            return true;

        } catch (\Throwable $e) {
            // Log failure with file and line for easier debugging
            ScheduledConversationLog::create([
                'scheduled_conversation_id' => $scheduled->id,
                'executed_at'               => now(),
                'status'                    => ScheduledConversationLog::STATUS_FAILED,
                'recipient_email'           => $recipientEmail,
                'error_message'             => $e->getMessage() . ' in ' . $e->getFile() . ':' . $e->getLine(),
                'created_at'               => now(),
            ]);

            $this->error("Failed to execute scheduled conversation #{$scheduled->id}: " . $e->getMessage());

            return false;
        }
    }

    /**
     * Get the recipient email address based on destination type.
     *
     * For internal: returns the mailbox email (used as the customer identity,
     * not as an SMTP recipient — no email is actually sent).
     * For customer: returns the customer's main email.
     * For email: returns the raw email address stored in destination_value.
     */
    protected function getRecipientEmail($scheduled)
    {
        switch ($scheduled->destination_type) {
            case ScheduledConversation::DESTINATION_INTERNAL:
                return $scheduled->mailbox->email;

            case ScheduledConversation::DESTINATION_CUSTOMER:
                $customer = Customer::find($scheduled->destination_value);
                return $customer ? $customer->getMainEmail() : null;

            case ScheduledConversation::DESTINATION_EMAIL:
                return $scheduled->destination_value;

            default:
                return null;
        }
    }

    /**
     * Get or create the FreeScout customer for the conversation.
     *
     * - internal:  The mailbox email is used as the customer. This is required because
     *              FreeScout's Conversation::create() always needs a customer object.
     *              Using the mailbox email makes the conversation appear self-contained.
     *
     * - customer:  The FreeScout customer selected by the user when creating the schedule.
     *
     * - email:     First tries to find an existing customer with that email. If multiple
     *              customers share the same email, the first one found is used. If none
     *              exists, a new customer is created automatically.
     */
    protected function getCustomer($scheduled)
    {
        switch ($scheduled->destination_type) {
            case ScheduledConversation::DESTINATION_INTERNAL:
                return $this->findOrCreateCustomerByEmail($scheduled->mailbox->email);

            case ScheduledConversation::DESTINATION_CUSTOMER:
                return Customer::find($scheduled->destination_value);

            case ScheduledConversation::DESTINATION_EMAIL:
                return $this->findOrCreateCustomerByEmail($scheduled->destination_value);

            default:
                return null;
        }
    }

    /**
     * Find an existing FreeScout customer by email address, or create a new one.
     * If multiple customers share the same email, returns the first one found.
     */
    protected function findOrCreateCustomerByEmail($email)
    {
        $customer = Customer::join('emails', 'customers.id', '=', 'emails.customer_id')
            ->where('emails.email', $email)
            ->select('customers.*')
            ->first();

        if ($customer) {
            return $customer;
        }

        // No customer found — create a minimal one with just the email
        $customer = Customer::create([
            'first_name' => '',
            'last_name'  => '',
        ]);
        $customer->emails()->create([
            'email' => $email,
            'type'  => 'work',
        ]);

        return $customer;
    }


    /**
     * Return the month name for a given month number (1-12).
     * Uses Laravel's translation system (__()) so it automatically respects
     * the app locale and any language file the module provides (es.json, etc.).
     * The keys match the English month names defined in the lang files.
     */
    protected function getMonthName(int $month): string
    {
        $months = [
            1  => 'January',   2  => 'February',  3  => 'March',
            4  => 'April',     5  => 'May',        6  => 'June',
            7  => 'July',      8  => 'August',     9  => 'September',
            10 => 'October',   11 => 'November',   12 => 'December',
        ];

        return __($months[$month] ?? '');
    }
    /**
     * Replace template variables in subject or body text.
     *
     * Available variables:
     * {customer_name} - Full name of the destination customer (empty for internal/email types)
     * {date}          - Current date in Y-m-d format
     * {time}          - Current time in H:i format
     * {mailbox_name}  - Name of the mailbox this scheduled conversation belongs to
     * {user_name}     - Full name of the user who created the scheduled conversation
     */
    protected function replaceVariables($text, $scheduled, $escapeHtml = false)
    {
        $customer = null;
        if ($scheduled->destination_type === ScheduledConversation::DESTINATION_CUSTOMER) {
            $customer = Customer::find($scheduled->destination_value);
        }

        $variables = [
            '{customer_name}' => $customer ? $customer->getFullName() : '[not available]',
            '{date}'          => now()->format('Y-m-d'),
            '{date_eu}'       => now()->format('d/m/Y'),
            '{date_us}'       => now()->format('m/d/Y'),
            '{time}'          => now()->format('H:i'),
            '{month}'         => strtolower($this->getMonthName(now()->month)),
            '{Month}'         => ucfirst(strtolower($this->getMonthName(now()->month))),
            '{MONTH}'         => strtoupper($this->getMonthName(now()->month)),
            '{year}'          => now()->format('Y'),
            '{mailbox_name}'  => $scheduled->mailbox->name,
            '{user_name}'     => $scheduled->user ? $scheduled->user->getFullName() : '[not available]',
        ];

        // Values such as {customer_name} may come from inbound emails: escape them in HTML bodies.
        if ($escapeHtml) {
            $variables = array_map(function ($v) {
                return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
            }, $variables);
        }

        return str_replace(array_keys($variables), array_values($variables), $text);
    }

    /**
     * Preview the next run date without saving — used as a pre-flight validation check.
     * Throws an exception if frequency_config contains invalid values.
     * This allows us to detect corrupt config BEFORE executing the conversation,
     * so we never end up with a conversation created but next_run_at not updated.
     *
     * @throws \Exception if frequency_config is invalid
     */
    protected function previewNextRun($scheduled)
    {
        $config = $scheduled->frequency_config;
        $dowNames = ['sunday', 'monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday'];

        switch ($scheduled->frequency_type) {
            case ScheduledConversation::FREQUENCY_ONCE:
                return null; // Once — no next run needed

            case ScheduledConversation::FREQUENCY_DAILY:
                return Carbon::now()->addDay()->setTimeFromTimeString($config['time']);

            case ScheduledConversation::FREQUENCY_WEEKLY:
                // Support both legacy day_of_week (int/string) and new days_of_week (array)
                if (isset($config['days_of_week']) && is_array($config['days_of_week'])) {
                    $days = array_map('intval', $config['days_of_week']);
                    if (empty($days)) {
                        throw new \Exception("days_of_week array is empty");
                    }
                    foreach ($days as $d) {
                        if (!isset($dowNames[$d])) {
                            throw new \Exception("Invalid day_of_week integer: {$d}");
                        }
                    }
                } else {
                    $rawDow = $config['day_of_week'];
                    if (is_numeric($rawDow)) {
                        if (!isset($dowNames[(int)$rawDow])) {
                            throw new \Exception("Invalid day_of_week integer: {$rawDow}");
                        }
                        $days = [(int)$rawDow];
                    } else {
                        $dowName = strtolower($rawDow);
                        if (!in_array($dowName, $dowNames)) {
                            throw new \Exception("Invalid day_of_week string: {$rawDow}");
                        }
                        $days = [array_search($dowName, $dowNames)];
                    }
                }
                sort($days);
                $now = Carbon::now();
                $currentDow = (int)$now->format('w');
                $best = null;
                foreach ($days as $targetDow) {
                    $diff = ($targetDow - $currentDow + 7) % 7;
                    $candidate = Carbon::now()->addDays($diff === 0 ? 7 : $diff)->setTimeFromTimeString($config['time']);
                    if ($best === null || $candidate < $best) {
                        $best = $candidate;
                    }
                }
                return $best;

            case ScheduledConversation::FREQUENCY_MONTHLY:
                $next = Carbon::now()->addMonth();
                $day  = min((int)$config['day'], $next->daysInMonth);
                return $next->day($day)->setTimeFromTimeString($config['time']);

            case ScheduledConversation::FREQUENCY_MONTHLY_ORDINAL:
                $rawDow = $config['day_of_week'];
                if (is_numeric($rawDow)) {
                    if (!isset($dowNames[(int)$rawDow])) {
                        throw new \Exception("Invalid day_of_week integer: {$rawDow}");
                    }
                    $dowName = $dowNames[(int)$rawDow];
                } else {
                    $dowName = strtolower($rawDow);
                    if (!in_array($dowName, $dowNames)) {
                        throw new \Exception("Invalid day_of_week string: {$rawDow}");
                    }
                }
                $next = new \DateTime("{$config['position']} {$dowName} of next month");
                return Carbon::instance($next)->setTimeFromTimeString($config['time']);

            case ScheduledConversation::FREQUENCY_YEARLY:
                return Carbon::now()->addYear()->month($config['month'])->day($config['day'])->setTimeFromTimeString($config['time']);

            case ScheduledConversation::FREQUENCY_QUARTERLY:
                // Find the next occurrence after now, starting from the configured day+month,
                // advancing 3 months at a time. Uses min() to handle month overflow (e.g. day 31 in June).
                $next = Carbon::createFromDate(Carbon::now()->year, (int)$config['month'], 1)
                    ->day(min((int)$config['day'], Carbon::createFromDate(Carbon::now()->year, (int)$config['month'], 1)->daysInMonth))
                    ->setTimeFromTimeString($config['time']);
                while ($next <= Carbon::now()) {
                    $next->addMonths(3);
                    $next->day(min((int)$config['day'], $next->daysInMonth));
                }
                return $next;

            case ScheduledConversation::FREQUENCY_EVERY_N_WEEKS:
                // Find the next occurrence of the configured day_of_week, then advance in
                // N-week multiples. setTimeFromTimeString ensures the configured time is kept.
                $n      = max(1, (int)$config['n']);
                $target = (int)$config['day_of_week'];
                $nowDow = (int)Carbon::now()->format('w');
                $diff   = ($target - $nowDow + 7) % 7;
                return Carbon::now()
                    ->addDays($diff === 0 ? $n * 7 : $diff + ($n - 1) * 7)
                    ->setTimeFromTimeString($config['time']);
        }

        return null;
    }

    /**
     * Calculate and set the next_run_at timestamp after a successful execution.
     *
     * Day-of-week convention: integer 0=Sunday, 1=Monday ... 6=Saturday (PHP date('w')).
     * This matches the values stored in frequency_config['day_of_week'].
     *
     * For FREQUENCY_ONCE: marks the scheduled conversation as expired (one-time only).
     * For all recurring types: advances to the next occurrence based on the frequency config.
     * If the next occurrence exceeds end_date, also marks as expired.
     */
    protected function calculateNextRun($scheduled)
    {
        $config = $scheduled->frequency_config;

        switch ($scheduled->frequency_type) {

            case ScheduledConversation::FREQUENCY_ONCE:
                // One-time execution — mark as expired after running
                $scheduled->status      = ScheduledConversation::STATUS_EXPIRED;
                $scheduled->next_run_at = null;
                break;

            case ScheduledConversation::FREQUENCY_DAILY:
                $scheduled->next_run_at = Carbon::now()
                    ->addDay()
                    ->setTimeFromTimeString($config['time']);
                break;

            case ScheduledConversation::FREQUENCY_WEEKLY:
                // Support both legacy day_of_week (int/string) and new days_of_week (array).
                // Find the nearest next day from the selected days array.
                $dowNames = ['sunday', 'monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday'];
                if (isset($config['days_of_week']) && is_array($config['days_of_week'])) {
                    $days = array_map('intval', $config['days_of_week']);
                } else {
                    $rawDow = $config['day_of_week'];
                    $days = [is_numeric($rawDow) ? (int)$rawDow : array_search(strtolower($rawDow), $dowNames)];
                }
                sort($days);
                $nowDow = (int)Carbon::now()->format('w');
                $best   = null;
                foreach ($days as $targetDow) {
                    $diff      = ($targetDow - $nowDow + 7) % 7;
                    $candidate = Carbon::now()->addDays($diff === 0 ? 7 : $diff)->setTimeFromTimeString($config['time']);
                    if ($best === null || $candidate < $best) {
                        $best = $candidate;
                    }
                }
                $scheduled->next_run_at = $best;
                break;

            case ScheduledConversation::FREQUENCY_MONTHLY:
                // Use min() to handle months shorter than the configured day.
                // e.g. day=31 in February -> executes on day 28/29.
                // Next month's calculation always uses the original configured day,
                // so if March has 31 days it will execute on the 31st as expected.
                $next = Carbon::now()->addMonth();
                $day  = min((int)$config['day'], $next->daysInMonth);
                $scheduled->next_run_at = $next->day($day)->setTimeFromTimeString($config['time']);
                break;

            case ScheduledConversation::FREQUENCY_MONTHLY_ORDINAL:
                // day_of_week: same defensive handling as weekly
                $dowNames = ['sunday', 'monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday'];
                $rawDow   = $config['day_of_week'];
                if (is_numeric($rawDow)) {
                    $dowName = $dowNames[(int)$rawDow];
                } else {
                    $dowName = strtolower($rawDow);
                }
                $next = new \DateTime("{$config['position']} {$dowName} of next month");
                $next = Carbon::instance($next)->setTimeFromTimeString($config['time']);
                $scheduled->next_run_at = $next;
                break;

            case ScheduledConversation::FREQUENCY_YEARLY:
                $scheduled->next_run_at = Carbon::now()
                    ->addYear()
                    ->month($config['month'])
                    ->day($config['day'])
                    ->setTimeFromTimeString($config['time']);
                break;

            case ScheduledConversation::FREQUENCY_QUARTERLY:
                // Advance 3 months from now, with day overflow handling.
                // Uses min() so e.g. day 31 in a month with 30 days executes on the last day.
                $next = Carbon::now()->addMonths(3);
                $day  = min((int)$config['day'], $next->daysInMonth);
                $scheduled->next_run_at = $next->day($day)->setTimeFromTimeString($config['time']);
                break;

            case ScheduledConversation::FREQUENCY_EVERY_N_WEEKS:
                // Advance exactly N weeks from now, landing on the configured day_of_week.
                // setTimeFromTimeString ensures the configured time is always preserved.
                $n      = max(1, (int)$config['n']);
                $target = (int)$config['day_of_week'];
                $nowDow = (int)Carbon::now()->format('w');
                $diff   = ($target - $nowDow + 7) % 7;
                $scheduled->next_run_at = Carbon::now()
                    ->addDays($diff === 0 ? $n * 7 : $diff + ($n - 1) * 7)
                    ->setTimeFromTimeString($config['time']);
                break;
        }

        // If next run exceeds end_date, expire the scheduled conversation
        if ($scheduled->end_date && $scheduled->next_run_at && $scheduled->next_run_at > $scheduled->end_date) {
            $scheduled->status      = ScheduledConversation::STATUS_EXPIRED;
            $scheduled->next_run_at = null;
        }

        $scheduled->save();
    }
}
