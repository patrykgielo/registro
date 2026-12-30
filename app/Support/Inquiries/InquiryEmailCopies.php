<?php

declare(strict_types=1);

namespace App\Support\Inquiries;

use App\Enums\TemplateKey;
use App\Models\EmailSend;
use Illuminate\Database\Eloquent\Builder;

/**
 * The notice to the company is stored in email_sends with the customer's data in it, so it lives
 * no longer than the inquiry. Call delete() before the inquiries go: afterwards their ids are lost.
 */
final class InquiryEmailCopies
{
    /** @param  array<int, int>  $inquiryIds */
    public function delete(array $inquiryIds): void
    {
        foreach (array_chunk($inquiryIds, 500) as $ids) {
            // Events go with the send (cascade).
            $this->query($ids)->delete();
        }
    }

    /** EmailService leaves the company empty when it sends from a queue worker. */
    public function assign(int $inquiryId, int $organizationId): void
    {
        $this->query([$inquiryId])->whereNull('organization_id')->update(['organization_id' => $organizationId]);
    }

    /** @param  array<int, int>  $inquiryIds */
    private function query(array $inquiryIds): Builder
    {
        return EmailSend::withoutGlobalScope('organization')
            ->where('template_key', TemplateKey::INQUIRY_RECEIVED->value)
            ->whereIn('metadata->inquiry_id', $inquiryIds);
    }
}
