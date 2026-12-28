<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\Service;
use App\Support\ContentGrid\ServiceGridQuery;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** The form of a product page: the product comes from the address. */
class ServiceInquiryController extends InquiryFormController
{
    public function store(Request $request, Service $service): JsonResponse
    {
        $tenant = $request->attributes->get('tenant');
        // The same 404 as an unknown address, so the answer does not say that a draft exists.
        if (! ServiceGridQuery::base($tenant)->whereKey($service->getKey())->exists()) {
            throw (new ModelNotFoundException)->setModel(Service::class, [$service->slug]);
        }

        return $this->accept(
            $request,
            $tenant,
            // With a price on the page there is nothing to answer without a question.
            messageRequired: ! $service->price_on_request,
            product: fn (): Service => $service,
        );
    }
}
