<?php

declare(strict_types=1);

namespace App\Services\Gdpr;

use App\Enums\TemplateKey;
use App\Models\AnalyticsEvent;
use App\Models\Appointment;
use App\Models\AuditLog;
use App\Models\Cart;
use App\Models\EmailSend;
use App\Models\Inquiry;
use App\Models\Order;
use App\Models\OrderItemExtensionRequest;
use App\Models\Rental;
use App\Models\ServiceAreaWaitlist;
use App\Models\SmsSend;
use App\Models\User;
use App\Models\UserAddress;
use App\Models\UserConsent;
use App\Models\UserVehicle;
use App\Support\Inquiries\InquiryEmailCopies;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Removes a customer's personal data from the account and everything that hangs on it, in
 * every organization. Orders, rentals, appointments and the opt-out lists stay.
 *
 * The caller holds the transaction and the lock on the user row.
 */
class AccountAnonymizer
{
    private const REMOVED = '[anonymized]';

    public function anonymize(User $user): void
    {
        $email = mb_strtolower($user->email);
        $phone = $user->phone_e164;
        // The random part: nobody can register the address in advance and block the deletion.
        $placeholder = "deleted_{$user->id}_".Str::lower(Str::random(16)).'@deleted.local';
        $records = $this->ownRecords($user);

        $this->scrubEmailHistory($user, $email, $placeholder, $records);
        $this->scrubSmsHistory($user, $phone, $records);
        $this->removeRelated($user, $email);
        $this->scrubAuditLog($user);
        $this->scrubAccount($user, $placeholder);

        AuditLog::create([
            'auditable_type' => User::class,
            'auditable_id' => $user->id,
            'event' => AuditLog::EVENT_ACCOUNT_ANONYMIZED,
            'old_values' => null,
            'new_values' => null,
            'user_id' => $user->id,
            'ip_address' => null,
            'user_agent' => null,
        ]);
    }

    private function scrubAccount(User $user, string $placeholder): void
    {
        // Quietly: the audit trail would otherwise keep a copy of every old value.
        // Opt-out times stay, as proof of the objection to marketing.
        $user->forceFill([
            'first_name' => 'Usunięty',
            'last_name' => 'Użytkownik',
            'email' => $placeholder,
            'email_verified_at' => null,
            'password' => Str::random(64),
            'remember_token' => Str::random(60),
            'app_authentication_secret' => null,
            'app_authentication_recovery_codes' => null,
            'phone_e164' => null,
            'street_name' => null,
            'street_number' => null,
            'city' => null,
            'postal_code' => null,
            'access_notes' => null,
            'billing_street' => null,
            'billing_building_number' => null,
            'billing_apartment_number' => null,
            'billing_postal_code' => null,
            'billing_city' => null,
            'nip' => null,
            'company_name' => null,
            'customer_type' => null,
            'pesel' => null,
            'regon' => null,
            'krs' => null,
            'sms_consent_given_at' => null,
            'sms_consent_ip' => null,
            'sms_consent_user_agent' => null,
            'email_marketing_consent_at' => null,
            'email_marketing_consent_ip' => null,
            'email_newsletter_consent_at' => null,
            'email_newsletter_consent_ip' => null,
            'sms_marketing_consent_at' => null,
            'sms_marketing_consent_ip' => null,
            'pending_email' => null,
            'pending_email_token' => null,
            'pending_email_expires_at' => null,
            'password_setup_token' => null,
            'password_setup_expires_at' => null,
            'deletion_requested_at' => null,
            'deletion_token' => null,
        ])->saveQuietly();
    }

    /**
     * @return array<string, list<int>> Keyed by the metadata field of sent messages
     */
    private function ownRecords(User $user): array
    {
        $ids = fn (string $model, string $column): array => $model::withoutGlobalScope('organization')
            ->where($column, $user->id)
            ->pluck('id')
            ->all();

        return [
            'order_id' => $ids(Order::class, 'user_id'),
            'rental_id' => $ids(Rental::class, 'customer_id'),
            'appointment_id' => $ids(Appointment::class, 'customer_id'),
        ];
    }

    /**
     * Messages about the customer's own records, sent to the customer: they may have gone to
     * an earlier address. Copies to the company are its own correspondence.
     *
     * @param  array<string, list<int>>  $records
     */
    private function orAboutOwnRecords(Builder $query, array $records): void
    {
        $query->orWhere(function (Builder $query) use ($records): void {
            $query->where(function (Builder $query) use ($records): void {
                foreach ($records as $field => $ids) {
                    $query->orWhereIn("metadata->{$field}", $ids);
                }
            })->where(fn (Builder $query) => $query
                ->whereNull('metadata->recipient_type')
                ->orWhere('metadata->recipient_type', 'customer'));
        });
    }

    /**
     * @param  array<string, list<int>>  $records
     */
    private function scrubEmailHistory(User $user, string $email, string $placeholder, array $records): void
    {
        $extensionRequestIds = OrderItemExtensionRequest::withoutGlobalScope('organization')
            ->whereIn('order_id', $records['order_id'])
            ->pluck('id')
            ->all();

        $ids = EmailSend::withoutGlobalScope('organization')
            ->where(function (Builder $query) use ($user, $email, $records, $extensionRequestIds): void {
                $query->whereRaw('LOWER(recipient_email) = ?', [$email])
                    ->orWhere('metadata->user_id', $user->id);
                $this->orAboutOwnRecords($query, $records);

                // The decision mails carry only the request id. The "requested" mail has the
                // same key, but it is the company's.
                $query->orWhere(fn (Builder $query) => $query
                    ->whereIn('template_key', [
                        TemplateKey::RENTAL_EXTENSION_APPROVED->value,
                        TemplateKey::RENTAL_EXTENSION_REJECTED->value,
                    ])
                    ->whereIn('metadata->extension_request_id', $extensionRequestIds));
            })
            ->pluck('id');

        // message_key stays: it keeps a queued retry from sending the message again.
        foreach ($ids->chunk(500) as $chunk) {
            DB::table('email_sends')->whereIn('id', $chunk->all())->update([
                'recipient_email' => $placeholder,
                'subject' => self::REMOVED,
                'body_html' => self::REMOVED,
                'body_text' => null,
                'metadata' => null,
                'error_message' => null,
            ]);

            DB::table('email_events')->whereIn('email_send_id', $chunk->all())->update(['event_data' => null]);
        }
    }

    /**
     * Phone numbers are not verified, so the number only counts while no other account has it,
     * and never for a message about an account or a record: that one has its own owner.
     *
     * @param  array<string, list<int>>  $records
     */
    private function scrubSmsHistory(User $user, ?string $phone, array $records): void
    {
        $ownNumber = filled($phone) && User::query()->where('phone_e164', $phone)->whereKeyNot($user->id)->doesntExist();

        $ids = SmsSend::withoutGlobalScope('organization')
            ->where(function (Builder $query) use ($user, $phone, $ownNumber, $records): void {
                $query->where('metadata->user_id', $user->id);
                $this->orAboutOwnRecords($query, $records);

                if ($ownNumber) {
                    $query->orWhere(fn (Builder $query) => $query
                        ->whereIn('phone_to', [$phone, ltrim($phone, '+')])
                        ->whereNull('metadata->user_id')
                        ->whereNull('metadata->appointment_id')
                        ->whereNull('metadata->order_id')
                        ->whereNull('metadata->rental_id'));
                }
            })
            ->pluck('id');

        foreach ($ids->chunk(500) as $chunk) {
            DB::table('sms_sends')->whereIn('id', $chunk->all())->update([
                'phone_to' => 'deleted',
                'message_body' => self::REMOVED,
                'metadata' => null,
                'error_message' => null,
            ]);

            DB::table('sms_events')->whereIn('sms_send_id', $chunk->all())->update(['event_data' => null]);
        }
    }

    private function removeRelated(User $user, string $email): void
    {
        UserAddress::withoutGlobalScope('organization')->where('user_id', $user->id)->delete();
        UserVehicle::withoutGlobalScope('organization')->where('user_id', $user->id)->delete();

        // Items go with the cart (cascade). A converted cart belongs to its order.
        Cart::withoutGlobalScope('organization')->where('user_id', $user->id)->where('status', '!=', 'converted')->delete();
        Cart::withoutGlobalScope('organization')->where('user_id', $user->id)->update(['customer_email' => null]);

        // By e-mail too: the deletion link was opened from that mailbox. Another account's
        // inquiries stay.
        $inquiries = Inquiry::withoutGlobalScope('organization')
            ->where(fn (Builder $query) => $query
                ->where('user_id', $user->id)
                ->orWhere(fn (Builder $query) => $query->whereNull('user_id')->whereRaw('LOWER(email) = ?', [$email])));
        // Ids first: the notices sent to the companies are found by them.
        app(InquiryEmailCopies::class)->delete((clone $inquiries)->pluck('id')->all());
        $inquiries->delete();

        ServiceAreaWaitlist::withoutGlobalScope('organization')->whereRaw('LOWER(email) = ?', [$email])->delete();

        UserConsent::query()->where('user_id', $user->id)->update(['ip_address' => null, 'user_agent' => null]);
        AnalyticsEvent::query()->where('user_id', $user->id)->update(['user_id' => null]);

        DB::table(config('auth.passwords.users.table'))->whereRaw('LOWER(email) = ?', [$email])->delete();

        // Other drivers end their sessions through the password hash.
        if (config('session.driver') === 'database') {
            DB::connection(config('session.connection'))->table(config('session.table'))->where('user_id', $user->id)->delete();
        }
    }

    private function scrubAuditLog(User $user): void
    {
        DB::table('audit_logs')
            ->whereIn('auditable_type', [User::class, 'authentication'])
            ->where('auditable_id', $user->id)
            ->update(['old_values' => null, 'new_values' => null, 'ip_address' => null, 'user_agent' => null]);
    }
}
