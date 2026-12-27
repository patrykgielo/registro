<?php

declare(strict_types=1);

namespace App\Filament\Support;

use App\Support\Cms\LinkAudit;
use App\Support\TenantFeature;
use Filament\Schemas\Components\Html;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\HtmlString;

/**
 * Editor warning above a block list: "N links in this content lead to hidden or deleted targets".
 * Invisible when there is nothing to say. Reads the SAVED content of the record (what the public site
 * renders), not the unsaved form state.
 */
final class LinkWarning
{
    public static function component(): Html
    {
        return Html::make(function (?Model $record): HtmlString {
            $audit = self::audit($record);

            return new HtmlString(view('filament.cms.link-warning', $audit)->render());
        })
            ->visible(fn (?Model $record): bool => self::audit($record)['count'] > 0)
            ->columnSpanFull();
    }

    /**
     * @return array{count: int, reasons: array<int, string>}
     */
    private static function audit(?Model $record): array
    {
        $organization = TenantFeature::currentTenant();

        if ($record === null || $organization === null) {
            return ['count' => 0, 'reasons' => []];
        }

        return app(LinkAudit::class)->unreachable($record->getAttribute('content'), $organization);
    }
}
