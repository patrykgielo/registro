---
paths:
  - "app/Http/Controllers/Auth/**"
  - "app/Http/Middleware/**"
  - "config/auth.php"
  - "config/session.php"
  - "bootstrap/app.php"
  - ".env.example"
---

# Security Rules

## Authentication

### Password Hashing
- Use bcrypt with 12+ rounds: `BCRYPT_ROUNDS=12`
- Never store plaintext passwords

### Session Security
- Enable encryption: `SESSION_ENCRYPT=true`
- Use secure cookies: `SESSION_SECURE_COOKIE=true` (production)
- Regenerate on login: `session()->regenerate()`

### Rate Limiting
```php
// routes/web.php - each auth POST carries its own named limit
Route::post('/login', [LoginController::class, 'login'])
    ->middleware([ResolveTenant::class, 'throttle:5,1,login']);
```

## Input Validation

### Never Trust User Input
```php
// BAD
$user = User::find($request->user_id);

// GOOD
$validated = $request->validated();
$user = User::findOrFail($validated['user_id']);
$this->authorize('view', $user);
```

### SQL Injection Prevention
```php
// BAD
DB::select("SELECT * FROM users WHERE email = '$email'");

// GOOD
DB::select("SELECT * FROM users WHERE email = ?", [$email]);
User::where('email', $email)->first(); // Best: Eloquent
```

## Mass Assignment

### Guarded Fields
Always guard sensitive fields in models:
```php
protected $guarded = [
    'id',
    'is_admin',
    'email_verified_at',
    'remember_token',
    'deletion_token',
];
```

## File Upload Security

### SVG Files - CRITICAL XSS RISK

SVG files can contain embedded JavaScript (`<script>` tags).

```php
// ❌ NIEBEZPIECZNE - SVG bez sanityzacji
FileUpload::make('logo')
    ->acceptedFileTypes(['image/svg+xml'])  // XSS vector!

// ✅ BEZPIECZNE - jedna implementacja: App\Support\Media\SvgLogoSanitizer
->saveUploadedFileUsing(function (TemporaryUploadedFile $file) {
    $path = $file->storePublicly('settings/logos', 'public');

    if ($file->getMimeType() === 'image/svg+xml') {
        // fail closed: odrzucony/pusty SVG -> plik usunięty + \Exception('SVG contains dangerous content')
        app(SvgLogoSanitizer::class)->sanitizeStoredFile($path);
    }
    return $path;
})
```

Nigdy `new Sanitizer` w wywołującym: przez kontener, żeby test strony mógł podmienić klasę i
udowodnić, że pole przez nią przechodzi. Szczegóły: `app/docs/features/svg-logo-sanitization.md`.

### Path Traversal Prevention

```php
// ❌ NIEBEZPIECZNE - brak walidacji
Storage::url($userProvidedPath);

// ✅ BEZPIECZNE - walidacja ścieżki
private function validateFilePath(string $path): ?string
{
    if (str_starts_with($path, '/')) return null;           // Absolute
    if (str_contains($path, '../')) return null;            // Traversal
    if (str_contains($path, 'livewire-tmp')) return null;   // Not finalized
    if (!Storage::disk('public')->exists($path)) return null;
    return $path;
}
```

### Magic Bytes Validation

Logo uploads: `App\Support\Media\RasterImageSignature::detect()` (PNG / JPEG / strict WebP) via
`LogoUploadStorer::store()` — never copy a signature list into a new caller. A bare `RIFF` prefix is NOT WebP
(WAV and AVI also start with `RIFF`); WebP is `RIFF` + 4 size bytes + `WEBP` at offset 8. Rejection is a
`ValidationException` keyed to the field, not `\Exception`. See `app/docs/features/svg-logo-sanitization.md`.

## OWASP Top 10 Checklist

- [ ] A01: Broken Access Control - Use Policies
- [ ] A02: Cryptographic Failures - Encrypt sensitive data
- [ ] A03: Injection - Use parameterized queries
- [ ] A04: Insecure Design - Rate limiting enabled
- [ ] A07: Auth Failures - 2FA for admins (recommended)
- [ ] **A08: Software and Data Integrity Failures** - SVG sanitization, magic bytes

## Strażnik tylko na GET nie strzeże niczego — POST `/customer/register` (2026-11-07)

**Problem:** POST na domenę główną tworzył konto klienta bez organizacji. Konto-sierota trzyma unikalny
e-mail i blokuje tej samej osobie późniejszą rejestrację u prawdziwego tenanta.

**Przyczyna:** `showRegistrationForm()` odsyłał gościa bez tenanta na login, ale `register()` (POST) nie
sprawdzał niczego: `ResolveTenant` przepuszcza domenę główną bez atrybutu `tenant`, a
`CheckRegistrationEnabled` dla `null` zwraca „włączone” (domyślne `true`). Formularz był zamknięty, jego
adres akcji — nie. Do tego `registered()` dopinał organizację tylko `if ($tenant instanceof Organization)`,
więc brak tenanta przechodził po cichu.

**Rozwiązanie:** jedna decyzja `redirectWithoutTenant()` w `RegisterController`, wołana przez GET i POST;
POST sprawdza ją PRZED walidacją (inaczej domena główna odpowiada „e-mail zajęty” anonimowym sondom).
Odpowiedź: redirect na `login`, tak jak formularz (nie 404). Czyta atrybut `tenant`, więc działa też na
stacku dedykowanym (`TENANT_SLUG` przypina tenanta niezależnie od subdomeny).

**Zapobieganie:** każda ochrona formularza (GET) musi mieć odpowiednik na jego akcji (POST) — wspólna
metoda lub wspólny middleware, nie dwie kopie warunku. Przy przeglądzie trasy z `ResolveTenant` bez
`RequireTenant` zapytaj: „co się stanie, gdy `tenant` jest `null`?” i szukaj `if ($tenant instanceof …)`
bez `else` w kontrolerze. Test: `tests/Feature/Auth/RegisterRequiresTenantTest.php`.
`SettingsManager::isRegistrationEnabledFor(null) === true` zostaje celowo (jedyni wołający: ten middleware
i `isRegistrationEnabled()` w layoucie/view composerze, gdzie `null` = domena główna).

## NIE ustawiaj TrustProxies „na wszelki wypadek" (incydent 2026-08-08)

`request()->ip()` jest tu **dowodem prawnym**, nie telemetrią: trafia do `users.sms_consent_ip`,
kolumn zgód marketingowych, `orders.rodo_accepted_ip`, `user_consents.ip_address`, `audit_logs`
i `maintenance_events`.

**Stan obecny jest POPRAWNY i celowy.** nginx jest brzegiem (`docker-compose.prod.yml` publikuje
`0.0.0.0:80`) i sięga PHP przez **fastcgi**, gdzie `fastcgi_param REMOTE_ADDR $remote_addr` niesie
adres realnego klienta. Nikt na tej ścieżce nie ustawia ani nie usuwa `X-Forwarded-For`, a Laravel
go ignoruje, bo **żaden proxy nie jest zaufany**.

```php
// ❌ NIGDY. Zaufanie każdemu proxy = zaufanie klientowi, bo klient jest jednym z hopów.
$middleware->trustProxies(at: '*');
```

Przy `at: '*'` dowolny odwiedzający wysyła `X-Forwarded-For: 1.2.3.4` i **to** ląduje w jego własnym
rekordzie zgody. Poprawka „naprawiająca" brakujące TrustProxies **niszczy dowód, który miała chronić**.

Skan dokumentacji 2026-08-08 zalecił dokładnie tę zmianę jako naprawę „zepsutych IP w zgodach RODO".
Zalecenie było błędne — wynikało z założenia `proxy_pass`, podczas gdy tu jest `fastcgi_pass`.
Zweryfikowane empirycznie: podrobiony nagłówek jest dziś ignorowany.

### Kiedy TrustProxies STANIE SIĘ wymagane

Gdy wejdzie brzeg per tenant (`_edge` nginx robiący `proxy_pass` do nginxa tenanta), `REMOTE_ADDR`
stanie się adresem kontenera brzegu — **dla wszystkich**. Dopiero wtedy trzeba zaufać proxy, ale:

- **wyłącznie CIDR sieci brzegowej**, nigdy `*`
- brzeg musi **nadpisywać** `X-Forwarded-For` (`proxy_set_header X-Forwarded-For $remote_addr`),
  a nie dopisywać przez `$proxy_add_x_forwarded_for` — inaczej klient wstrzykuje pierwszy wpis
- to samo dotyczy `X-Forwarded-Host`: bez nadpisania link resetu hasła da się przekierować

Strażnik: `tests/Feature/Security/ClientIpTrustTest.php` — pada przy `at: '*'`, zweryfikowany mutacją.
