{{-- Inline styles and a table around: mail clients drop anything else. No images, every state is a word.
     Contrast on #f9fafb: #111827 17:1, #4b5563 7.2:1. Outlook on Windows ignores max-width and table margins. --}}
<!--[if mso]><table role="presentation" width="600" align="center" cellpadding="0" cellspacing="0"><tr><td><![endif]-->
<table role="presentation" width="100%" align="center" cellpadding="0" cellspacing="0" style="max-width:600px;margin:0 auto;border-collapse:separate;">
<tr>
<td lang="{{ $language }}" style="padding:16px;background-color:#f9fafb;border:1px solid #d1d5db;border-radius:8px;font-family:Arial,Helvetica,sans-serif;font-size:15px;line-height:1.5;color:#111827;text-align:left;word-break:break-word;">
<h2 style="margin:0 0 8px;font-family:Arial,Helvetica,sans-serif;font-size:17px;line-height:1.4;font-weight:bold;color:#111827;">{{ $wording->headline() }}</h2>
@foreach($wording->summary() as $sentence)
<p style="margin:0 0 4px;color:#111827;">{{ $sentence }}</p>
@endforeach
<ol style="margin:12px 0 0 24px;padding:0;">
@foreach($wording->steps() as $step)
<li style="margin:0 0 6px;padding:0;color:{{ $step['isCurrent'] ? '#111827;font-weight:bold' : '#4b5563' }};">{{ $step['title'] }}: {{ $step['state'] }}</li>
@endforeach
</ol>
</td>
</tr>
</table>
<!--[if mso]></td></tr></table><![endif]-->
<div style="height:24px;line-height:24px;font-size:1px;">&nbsp;</div>
