<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Actions\Inquiries\SubmitInquiry;
use App\Models\Service;
use App\Support\Inquiries\InquiryFormGuard;
use App\Support\LocationContext;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ServiceInquiryController extends Controller
{
    /** Request attribute set once a record exists; the per-mailbox limiter counts only those. */
    public const STORED = 'inquiry_stored';

    public function store(
        Request $request,
        Service $service,
        InquiryFormGuard $guard,
        LocationContext $locations,
        SubmitInquiry $submit,
    ): JsonResponse {
        $tenant = $request->attributes->get('tenant');
        abort_unless($service->organization_id === $tenant->id && $service->is_active, 404);
        abort_unless($service->price_on_request, 422, 'This service does not accept price inquiries.');

        // A bot gets the same answer as a customer, and nothing is stored.
        if ($guard->isAutomated($request)) {
            return response()->json(['success' => true]);
        }

        $data = $request->validate($this->rules($request, $guard), [
            InquiryFormGuard::TOKEN.'.required' => __('services.inquiry.reload'),
        ]);
        unset($data[InquiryFormGuard::TOKEN]);

        $submit->handle(
            $tenant,
            $service,
            $data,
            $request->user(),
            $locations->selected(),
            $this->sourcePath($request),
        );
        $request->attributes->set(self::STORED, true);

        return response()->json(['success' => true]);
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    private function rules(Request $request, InquiryFormGuard $guard): array
    {
        // Dates, not the word "today": the message prints the parameter as it is.
        $today = today()->toDateString();
        $latest = today()->addYears(2)->toDateString();
        $noControlCharacters = 'not_regex:/[\x00-\x1F\x7F]/';

        return [
            'name' => ['required', 'string', 'max:100', $noControlCharacters],
            // "filter" refuses the forms the mailer cannot use as a Reply-To address. It lets a
            // quoted local part through, which can carry anything into a mail client or a CSV.
            'email' => ['required', 'string', 'email:rfc,filter', 'not_regex:/"/', 'max:255'],
            'phone' => ['nullable', 'string', 'max:20', $noControlCharacters],
            'message' => ['nullable', 'string', 'max:1000'],
            'date_from' => ['nullable', 'required_with:date_to', 'date_format:Y-m-d', 'after_or_equal:'.$today, 'before_or_equal:'.$latest],
            'date_to' => array_merge(
                ['nullable', 'date_format:Y-m-d', 'after_or_equal:'.$today, 'before_or_equal:'.$latest],
                $request->filled('date_from') ? ['after_or_equal:date_from'] : [],
            ),
            InquiryFormGuard::TOKEN => [
                'required',
                'string',
                function (string $attribute, mixed $value, Closure $fail) use ($guard): void {
                    if ($guard->renderedAt($value) === null) {
                        $fail(__('services.inquiry.reload'));
                    }
                },
            ],
        ];
    }

    /** The path of the page the form was sent from, for the company to see. Never used as a link. */
    private function sourcePath(Request $request): ?string
    {
        $referer = (string) $request->headers->get('referer');
        $path = parse_url($referer, PHP_URL_PATH);

        if (parse_url($referer, PHP_URL_HOST) !== $request->getHost() || ! is_string($path)) {
            return null;
        }

        return mb_substr($path, 0, 255);
    }
}
