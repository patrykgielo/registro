<?php

declare(strict_types=1);

namespace Tests\Feature\Contact;

use Tests\TestCase;

/** The dialog also serves companies that only sell services. */
class AskDialogWordingTest extends TestCase
{
    public function test_the_ask_dialog_does_not_speak_of_equipment(): void
    {
        foreach (['pl' => 'sprzęt', 'en' => 'equipment'] as $locale => $word) {
            foreach (['title', 'intro'] as $key) {
                $this->assertStringNotContainsStringIgnoringCase($word, trans("storefront.ask_modal.{$key}", [], $locale), "{$locale}.{$key}");
            }
        }
    }
}
