<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Actions\Inquiries\SubmitInquiry;
use App\Models\Organization;
use App\Models\Service;
use App\Support\Inquiries\InquiryFormGuard;
use App\Support\LocationContext;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** What the two inquiry routes share: bot filter, field rules, saving. */
abstract class InquiryFormController extends Controller
{
    /** Request attribute set once a record exists; the per-mailbox limiter counts only those. */
    public const STORED = 'inquiry_stored';

    public function __construct(
        private readonly InquiryFormGuard $guard,
        private readonly LocationContext $locations,
        private readonly SubmitInquiry $submit,
    ) {}

    /**
     * @param  array<string, array<int, mixed>>  $extraRules
     * @param  Closure(array<string, mixed>): ?Service  $product  gets the validated data
     */
    protected function accept(
        Request $request,
        Organization $tenant,
        bool $messageRequired,
        Closure $product,
        array $extraRules = [],
    ): JsonResponse {
        // Nobody would see the inquiry: the panel has no list for this company.
        abort_unless($tenant->receivesInquiries(), 404);

        // A bot gets the same answer as a customer, and nothing is stored.
        if ($this->guard->isAutomated($request)) {
            return response()->json(['success' => true]);
        }

        $data = $request->validate($this->rules($request, $messageRequired) + $extraRules, [
            InquiryFormGuard::TOKEN.'.required' => __('services.inquiry.reload'),
        ]);
        $service = $product($data);
        unset($data[InquiryFormGuard::TOKEN], $data['service_id']);

        $this->submit->handle(
            $tenant,
            $service,
            $data,
            $request->user(),
            $this->locations->selected(),
            $this->sourcePath($request),
        );
        $request->attributes->set(self::STORED, true);

        return response()->json(['success' => true]);
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    private function rules(Request $request, bool $messageRequired): array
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
            'message' => [$messageRequired ? 'required' : 'nullable', 'string', 'max:1000'],
            'date_from' => ['nullable', 'required_with:date_to', 'date_format:Y-m-d', 'after_or_equal:'.$today, 'before_or_equal:'.$latest],
            'date_to' => array_merge(
                ['nullable', 'date_format:Y-m-d', 'after_or_equal:'.$today, 'before_or_equal:'.$latest],
                $request->filled('date_from') ? ['after_or_equal:date_from'] : [],
            ),
            InquiryFormGuard::TOKEN => [
                'required',
                'string',
                function (string $attribute, mixed $value, Closure $fail): void {
                    if ($this->guard->renderedAt($value) === null) {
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
