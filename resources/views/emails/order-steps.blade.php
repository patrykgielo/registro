{{-- Inline styles and tables only: mail clients drop anything else. No images; the headline says what is now, a finished
     step has its own words, and every mark has a name for a screen reader. The list is a table, not <ol>: mail clients
     cannot change the number of one item into a mark. Outlook on Windows ignores max-width and table margins, and passes
     no font into a nested table. Contrast on #f9fafb: #111827 17:1, #4b5563 7.2:1. --}}
<!--[if mso]><table role="presentation" width="600" align="center" cellpadding="0" cellspacing="0"><tr><td><![endif]-->
<table role="presentation" width="100%" align="center" cellpadding="0" cellspacing="0" style="max-width:600px;margin:0 auto;border-collapse:separate;">
<tr>
<td lang="{{ $language }}" style="padding:16px;background-color:#f9fafb;border:1px solid #d1d5db;border-radius:8px;font-family:Arial,Helvetica,sans-serif;font-size:15px;line-height:1.5;color:#111827;text-align:left;word-break:break-word;">
<h2 style="margin:0 0 8px;font-family:Arial,Helvetica,sans-serif;font-size:17px;line-height:1.4;font-weight:bold;color:#111827;">{{ $wording->headline() }}</h2>
@foreach($wording->summary() as $sentence)
<p style="margin:0 0 4px;color:#111827;">{{ $sentence }}</p>
@endforeach
<div style="height:12px;line-height:12px;font-size:1px;">&nbsp;</div>
<table role="list" width="100%" cellpadding="0" cellspacing="0">
<tbody role="presentation">
@foreach($wording->steps() as $step)
@php($look = 'font-family:Arial,Helvetica,sans-serif;font-size:15px;line-height:1.5;text-align:left;'.($step['isCurrent'] ? 'color:#111827;font-weight:bold' : 'color:#4b5563'))
<tr role="listitem"@if($step['isCurrent']) aria-current="step"@endif>
<td valign="top" style="width:24px;padding:0 0 8px;{{ $look }};">@if($step['markName'])<span role="img" aria-label="{{ $step['markName'] }}">{{ $step['mark'] }}</span>@else{{ $step['mark'] }}@endif</td>
<td valign="top" style="padding:0 0 8px;{{ $look }};">{{ $step['text'] }}</td>
</tr>
@endforeach
</tbody>
</table>
</td>
</tr>
</table>
<!--[if mso]></td></tr></table><![endif]-->
<div style="height:24px;line-height:24px;font-size:1px;">&nbsp;</div>
