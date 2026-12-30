<?php

declare(strict_types=1);

namespace App\Services\Gdpr;

use App\Models\Appointment;
use App\Models\Inquiry;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\OrderItemExtensionRequest;
use App\Models\Payment;
use App\Models\Rental;
use App\Models\User;
use App\Models\UserAddress;
use App\Models\UserConsent;
use App\Models\UserVehicle;
use Carbon\CarbonInterface;

/**
 * GDPR Art. 15/20 export of one customer's data, for the rental company they download it from.
 *
 * Every field is listed here explicitly - never `toArray()` on a model - so a new column does not
 * reach the file until someone decides it should. Deliberately absent: password and every token,
 * payment gateway identifiers and webhook payloads, staff-only notes (`orders.notes`,
 * `orders.deposit_notes`, `payments.notes`, `rentals.notes`), staff
 * identities (`payments.recorded_by`, `appointments.staff_id`, `approved_by_user_id`) and Google's
 * address internals (`user_addresses.place_id`/`components`,
 * `appointments.location_place_id`/`location_components`).
 *
 * Inquiries: the ones sent while signed in. The form is public and registration does not prove
 * that the address is the customer's, so those sent as a guest are matched by e-mail only once the
 * address is verified. The team's internal note is left out.
 *
 * Tenant scope: orders, payments, extension requests, rentals, appointments, inquiries, addresses and vehicles
 * all carry BelongsToOrganization, so inside a request the file only holds the current tenant's rows.
 * Do not add `withoutGlobalScope` here. The account itself and `user_consents` are global per user.
 */
class DataExportService
{
    /**
     * @return array<string, mixed>
     */
    public function exportUserData(User $user): array
    {
        $user = $user->fresh();
        if (! $user) {
            throw new \RuntimeException('User no longer exists');
        }

        return [
            'export_info' => [
                'generated_at' => now()->toIso8601String(),
                'user_id' => $user->id,
                'format' => 'JSON',
                'locale' => app()->getLocale(),
                'gdpr_article' => 'Article 20 - Right to Data Portability',
            ],
            'account' => $this->account($user),
            'company' => $this->company($user),
            'billing_address' => $this->billingAddress($user),
            'saved_address' => $this->savedAddress($user),
            'marketing_preferences' => $this->marketingPreferences($user),
            'addresses' => $this->addresses($user),
            'vehicles' => $this->vehicles($user),
            'appointments' => $this->appointments($user),
            'rentals' => $this->rentals($user),
            'orders' => $this->orders($user),
            'inquiries' => $this->inquiries($user),
            'consents' => $this->consents($user),
        ];
    }

    private function account(User $user): array
    {
        return [
            'first_name' => $user->first_name,
            'last_name' => $user->last_name,
            'email' => $user->email,
            'pending_email' => $user->pending_email,
            'phone' => $user->phone_e164,
            'preferred_language' => $user->preferred_language,
            'created_at' => $this->dateTime($user->created_at),
            'email_verified_at' => $this->dateTime($user->email_verified_at),
            'deletion_requested_at' => $this->dateTime($user->deletion_requested_at),
        ];
    }

    private function company(User $user): array
    {
        return [
            'customer_type' => $user->customer_type,
            'company_name' => $user->company_name,
            'nip' => $user->nip,
            'pesel' => $user->pesel,
            'regon' => $user->regon,
            'krs' => $user->krs,
        ];
    }

    private function billingAddress(User $user): array
    {
        return [
            'street' => $user->billing_street,
            'building_number' => $user->billing_building_number,
            'apartment_number' => $user->billing_apartment_number,
            'postal_code' => $user->billing_postal_code,
            'city' => $user->billing_city,
        ];
    }

    private function savedAddress(User $user): array
    {
        return [
            'street_name' => $user->street_name,
            'street_number' => $user->street_number,
            'postal_code' => $user->postal_code,
            'city' => $user->city,
            'access_notes' => $user->access_notes,
        ];
    }

    private function marketingPreferences(User $user): array
    {
        return [
            'sms' => [
                'consent_given_at' => $this->dateTime($user->sms_consent_given_at),
                'consent_ip' => $user->sms_consent_ip,
                'consent_user_agent' => $user->sms_consent_user_agent,
                'opted_out_at' => $this->dateTime($user->sms_opted_out_at),
                'opt_out_method' => $user->sms_opt_out_method,
            ],
            'email_marketing' => [
                'consent_given_at' => $this->dateTime($user->email_marketing_consent_at),
                'consent_ip' => $user->email_marketing_consent_ip,
                'opted_out_at' => $this->dateTime($user->email_marketing_opted_out_at),
            ],
            'email_newsletter' => [
                'consent_given_at' => $this->dateTime($user->email_newsletter_consent_at),
                'consent_ip' => $user->email_newsletter_consent_ip,
                'opted_out_at' => $this->dateTime($user->email_newsletter_opted_out_at),
            ],
            'sms_marketing' => [
                'consent_given_at' => $this->dateTime($user->sms_marketing_consent_at),
                'consent_ip' => $user->sms_marketing_consent_ip,
                'opted_out_at' => $this->dateTime($user->sms_marketing_opted_out_at),
            ],
        ];
    }

    private function addresses(User $user): array
    {
        return $user->addresses()->orderBy('id')->get()
            ->map(fn (UserAddress $address): array => [
                'address' => $address->address,
                'nickname' => $address->nickname,
                'latitude' => $address->latitude,
                'longitude' => $address->longitude,
                'is_default' => $address->is_default,
                'created_at' => $this->dateTime($address->created_at),
            ])
            ->all();
    }

    private function vehicles(User $user): array
    {
        return $user->vehicles()->with(['vehicleType', 'carBrand', 'carModel'])->orderBy('id')->get()
            ->map(fn (UserVehicle $vehicle): array => [
                'type' => $vehicle->vehicleType?->name,
                'brand' => $vehicle->brand_name,
                'model' => $vehicle->model_name,
                'year' => $vehicle->year,
                'nickname' => $vehicle->nickname,
                'is_default' => $vehicle->is_default,
                'created_at' => $this->dateTime($vehicle->created_at),
            ])
            ->all();
    }

    private function appointments(User $user): array
    {
        return $user->customerAppointments()
            ->with(['service', 'vehicleType', 'carBrand', 'carModel'])
            ->orderBy('id')
            ->get()
            ->map(fn (Appointment $appointment): array => [
                'service' => $appointment->service_name_at_booking ?? $appointment->service?->name,
                'date' => $this->date($appointment->appointment_date),
                'start_time' => $appointment->start_time?->format('H:i'),
                'end_time' => $appointment->end_time?->format('H:i'),
                'status' => $appointment->status?->value,
                'price' => $appointment->service_price_at_booking,
                // Written by the customer in the booking form and shown back to them on their
                // appointment list, so not an internal note even though staff can edit the field.
                'remarks' => $appointment->notes,
                'cancellation_reason' => $appointment->cancellation_reason,
                'location_address' => $appointment->location_address,
                'latitude' => $this->coordinate($appointment->location_latitude),
                'longitude' => $this->coordinate($appointment->location_longitude),
                'service_location_type' => $appointment->service_location_type,
                'notify_email' => (bool) $appointment->notify_email,
                'notify_sms' => (bool) $appointment->notify_sms,
                'contact' => [
                    'first_name' => $appointment->first_name,
                    'last_name' => $appointment->last_name,
                    'email' => $appointment->email,
                    'phone' => $appointment->phone,
                ],
                'vehicle' => [
                    'type' => $appointment->vehicleType?->name,
                    'brand' => $appointment->carBrand?->name ?? $appointment->vehicle_custom_brand,
                    'model' => $appointment->carModel?->name ?? $appointment->vehicle_custom_model,
                    'year' => $appointment->vehicle_year,
                    'registration_number' => $appointment->registration_number,
                ],
                'invoice' => [
                    'requested' => $appointment->invoice_requested,
                    'company_name' => $appointment->invoice_company_name,
                    'nip' => $appointment->invoice_nip,
                    'street' => $appointment->invoice_street,
                    'street_number' => $appointment->invoice_street_number,
                    'postal_code' => $appointment->invoice_postal_code,
                    'city' => $appointment->invoice_city,
                ],
                'created_at' => $this->dateTime($appointment->created_at),
                'completed_at' => $this->dateTime($appointment->completed_at),
                'cancelled_at' => $this->dateTime($appointment->cancelled_at),
            ])
            ->all();
    }

    /**
     * Rentals entered by staff in the panel (the storefront checkout creates orders instead).
     */
    private function rentals(User $user): array
    {
        return $user->rentalsAsCustomer()->with('service')->orderBy('id')->get()
            ->map(fn (Rental $rental): array => [
                'service' => $rental->service?->name,
                'quantity' => $rental->quantity,
                'start_date' => $this->date($rental->start_date),
                'end_date' => $this->date($rental->end_date),
                'status' => $rental->status?->value,
                'total_price' => $rental->total_price,
                'deposit_amount' => $rental->deposit_amount,
                'contact' => [
                    'first_name' => $rental->first_name,
                    'last_name' => $rental->last_name,
                    'email' => $rental->email,
                    'phone' => $rental->phone,
                ],
                'invoice' => [
                    'requested' => $rental->invoice_requested,
                    'company_name' => $rental->invoice_company_name,
                    'nip' => $rental->invoice_nip,
                    'street' => $rental->invoice_street,
                    'street_number' => $rental->invoice_street_number,
                    'postal_code' => $rental->invoice_postal_code,
                    'city' => $rental->invoice_city,
                ],
                // Typed by staff but addressed to the customer: RentalCancelledNotification e-mails it.
                'cancellation_reason' => $rental->cancellation_reason,
                'created_at' => $this->dateTime($rental->created_at),
            ])
            ->all();
    }

    private function orders(User $user): array
    {
        return $user->orders()
            ->with(['items.extensionRequests', 'payments'])
            ->orderBy('id')
            ->get()
            ->map(fn (Order $order): array => [
                'order_number' => $order->order_number,
                'status' => (string) $order->status,
                'settlement_method' => $order->settlement_method,
                'currency' => $order->currency,
                'subtotal' => $order->subtotal,
                'discount_amount' => $order->discount_amount,
                'tax_amount' => $order->tax_amount,
                'total_amount' => $order->total_amount,
                'created_at' => $this->dateTime($order->created_at),
                'paid_at' => $this->dateTime($order->paid_at),
                'cancelled_at' => $this->dateTime($order->cancelled_at),
                'completed_at' => $this->dateTime($order->completed_at),
                'ordered_from_ip' => $order->ip_address,
                'customer_type' => $order->customer_type,
                'contact' => [
                    'first_name' => $order->customer_first_name,
                    'last_name' => $order->customer_last_name,
                    'email' => $order->customer_email,
                    'phone' => $order->customer_phone,
                    'pesel' => $order->customer_pesel,
                ],
                'customer_address' => [
                    'street' => $order->customer_street,
                    'building_number' => $order->customer_building,
                    'apartment_number' => $order->customer_apartment,
                    'postal_code' => $order->customer_postal_code,
                    'city' => $order->customer_city,
                ],
                'invoice' => [
                    'requested' => $order->invoice_requested,
                    'company_name' => $order->invoice_company_name,
                    'nip' => $order->invoice_nip,
                    'street' => $order->invoice_street,
                    'street_number' => $order->invoice_street_number,
                    'postal_code' => $order->invoice_postal_code,
                    'city' => $order->invoice_city,
                ],
                'business' => [
                    'regon' => $order->company_regon,
                    'krs' => $order->company_krs,
                    'contact_name' => $order->company_contact_name,
                    'signatory_id_number' => $order->signatory_id_number,
                ],
                'pickup_person' => [
                    'name' => $order->pickup_person_name,
                    'id_number' => $order->pickup_person_id_number,
                ],
                'pickup_location' => [
                    'name' => $order->pickup_location_name,
                    'address' => $order->pickup_location_address,
                ],
                'deposit' => [
                    'amount' => $order->deposit_amount,
                    'status' => $order->deposit_status,
                    'collected_at' => $this->dateTime($order->deposit_collected_at),
                    'returned_at' => $this->dateTime($order->deposit_returned_at),
                ],
                'legal_acceptances' => [
                    'rodo_accepted_at' => $this->dateTime($order->rodo_accepted_at),
                    'terms_accepted_at' => $this->dateTime($order->terms_accepted_at),
                    'withdrawal_exclusion_accepted_at' => $this->dateTime($order->withdrawal_exclusion_accepted_at),
                    'accepted_from_ip' => $order->rodo_accepted_ip,
                ],
                'items' => $order->items->map(fn (OrderItem $item): array => $this->orderItem($item))->all(),
                'payments' => $order->payments->map(fn (Payment $payment): array => [
                    'method' => $payment->method,
                    // Stored in grosze; written out in the order's own unit and format.
                    'amount' => number_format($payment->amount / 100, 2, '.', ''),
                    'currency' => $payment->currency,
                    'status' => $payment->status,
                    'created_at' => $this->dateTime($payment->created_at),
                    'verified_at' => $this->dateTime($payment->verified_at),
                ])->all(),
            ])
            ->all();
    }

    private function orderItem(OrderItem $item): array
    {
        return [
            'service_name' => $item->service_name,
            'unit_identifier' => $item->service_unit_identifier_snapshot,
            'quantity' => $item->quantity,
            'start_date' => $this->date($item->start_date),
            'end_date' => $this->date($item->end_date),
            'rental_days' => $item->rental_days,
            'unit_price' => $item->unit_price,
            'total_price' => $item->total_price,
            'deposit_amount' => $item->deposit_amount,
            'extension_requests' => $item->extensionRequests
                ->map(fn (OrderItemExtensionRequest $request): array => [
                    'status' => $request->status?->value,
                    'original_end_date' => $this->date($request->original_end_date),
                    'requested_end_date' => $this->date($request->requested_end_date),
                    'additional_days' => $request->additional_days,
                    'additional_amount' => $request->additional_amount,
                    'customer_message' => $request->customer_notes,
                    // Sent to the customer by e-mail, so it is not an internal note.
                    'rejection_reason' => $request->rejection_reason,
                    'created_at' => $this->dateTime($request->created_at),
                    'approved_at' => $this->dateTime($request->approved_at),
                ])
                ->all(),
        ];
    }

    private function inquiries(User $user): array
    {
        return Inquiry::query()
            ->where(function ($query) use ($user): void {
                $query->where('user_id', $user->id);

                if ($user->email_verified_at !== null) {
                    $query->orWhere(fn ($query) => $query
                        ->whereNull('user_id')
                        ->whereRaw('LOWER(email) = ?', [mb_strtolower($user->email)]));
                }
            })
            ->with('location')
            ->orderBy('id')
            ->get()
            ->map(fn (Inquiry $inquiry): array => [
                'product' => $inquiry->service_name,
                'branch' => $inquiry->location?->name,
                'name' => $inquiry->name,
                'email' => $inquiry->email,
                'phone' => $inquiry->phone,
                'date_from' => $this->date($inquiry->date_from),
                'date_to' => $this->date($inquiry->date_to),
                'message' => $inquiry->message,
                'status' => $inquiry->status->value,
                'created_at' => $this->dateTime($inquiry->created_at),
                'closed_at' => $this->dateTime($inquiry->closed_at),
            ])
            ->all();
    }

    private function consents(User $user): array
    {
        return $user->consents()->orderBy('id')->get()
            ->map(fn (UserConsent $consent): array => [
                'type' => $consent->consent_type,
                'action' => $consent->action,
                'recorded_at' => $this->dateTime($consent->created_at),
                'source' => $consent->source,
                'version' => $consent->consent_version,
                'ip_address' => $consent->ip_address,
                'user_agent' => $consent->user_agent,
            ])
            ->all();
    }

    /**
     * One format on every database: the column is decimal, without a cast on Appointment.
     */
    private function coordinate(mixed $value): ?string
    {
        return $value === null ? null : number_format((float) $value, 8, '.', '');
    }

    private function date(?CarbonInterface $value): ?string
    {
        return $value?->toDateString();
    }

    private function dateTime(?CarbonInterface $value): ?string
    {
        return $value?->toIso8601String();
    }
}
