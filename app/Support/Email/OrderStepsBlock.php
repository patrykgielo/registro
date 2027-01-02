<?php

declare(strict_types=1);

namespace App\Support\Email;

use App\Enums\OrderParty;
use App\Support\Rental\OrderJourney;
use App\Support\Rental\OrderJourneyWording;

/**
 * The steps of an order at the top of an e-mail. The system adds them, not the template, so a company with its own
 * template has them too.
 */
final readonly class OrderStepsBlock
{
    public function __construct(
        private OrderJourney $journey,
        private OrderParty $reader,
        private bool $extensionWaits = false,
    ) {}

    public function addToHtml(string $html, string $language): string
    {
        $block = view('emails.order-steps', [
            'wording' => $this->wording($language),
            'language' => $language,
        ])->render();

        return substr_replace($html, $block, $this->startOfContent($html), 0);
    }

    public function addToText(string $text, string $language): string
    {
        $wording = $this->wording($language);
        $lines = [$wording->headline(), ...$wording->summary(), ''];

        foreach ($wording->steps() as $index => $step) {
            $lines[] = ($index + 1).'. '.$step['title'].': '.$step['state'];
        }

        return implode("\n", $lines)."\n\n---\n\n".$text;
    }

    private function wording(string $language): OrderJourneyWording
    {
        return new OrderJourneyWording($this->journey, $this->reader, $language, $this->extensionWaits);
    }

    /** A company may keep a complete HTML document as its template; there the steps go inside <body>. */
    private function startOfContent(string $html): int
    {
        // Blanked, not removed: the offsets must still fit the original.
        $withoutComments = preg_replace_callback(
            '/<!--.*?-->/s',
            fn (array $comment): string => str_repeat(' ', strlen($comment[0])),
            $html
        ) ?? $html;

        $attributes = '(?:[^>"\']++|"[^"]*+"|\'[^\']*+\')*+';

        foreach (["/<body\b{$attributes}>/i", '/<\/head\s*>/i', "/<html\b{$attributes}>/i"] as $tag) {
            if (preg_match($tag, $withoutComments, $found, PREG_OFFSET_CAPTURE) === 1) {
                return $found[0][1] + strlen($found[0][0]);
            }
        }

        return 0;
    }
}
