<p>{{ __('account.data_export.mail.greeting', ['name' => $firstName]) }}</p>
<p>{{ __('account.data_export.mail.downloaded', ['time' => $downloadedAt, 'company' => $brandName]) }}</p>
<p>{{ __('account.data_export.mail.not_you') }}</p>
<p style="margin:24px 0;">
<a href="{{ $securityUrl }}" style="display:inline-block;padding:12px 24px;background-color:#111827;color:#ffffff;text-decoration:none;border-radius:6px;">{{ __('account.data_export.mail.button') }}</a>
</p>
