{!! __('account.data_export.mail.greeting', ['name' => $firstName]) !!}

{!! __('account.data_export.mail.downloaded', ['time' => $downloadedAt, 'company' => $brandName]) !!}

{!! __('account.data_export.mail.not_you') !!}

{!! __('account.data_export.mail.button') !!}: {!! $securityUrl !!}

{!! $brandName !!}
