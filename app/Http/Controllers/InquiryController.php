<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\Service;
use App\Support\ContentGrid\ServiceGridQuery;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** The form of the "inquiry_form" page block: the customer may name a product or none. */
class InquiryController extends InquiryFormController
{
    public function store(Request $request): JsonResponse
    {
        $tenant = $request->attributes->get('tenant');

        return $this->accept(
            $request,
            $tenant,
            messageRequired: true,
            product: fn (array $data): ?Service => isset($data['service_id'])
                ? ServiceGridQuery::base($tenant)->findOrFail($data['service_id'])
                : null,
            extraRules: [
                'service_id' => [
                    'bail',
                    'nullable',
                    'integer',
                    // The set the block lists from: a hidden product answers like an unknown one.
                    Rule::exists('services', 'id')->where(
                        fn (Builder $query) => $query->whereIn('id', ServiceGridQuery::base($tenant)->select('services.id'))
                    ),
                ],
            ],
        );
    }
}
