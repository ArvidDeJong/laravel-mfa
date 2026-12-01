## darvis/laravel-mfa

This package handles login for the session guards listed in `config/mfa.php` (key `mfa`): a mailed code and link, text message, authenticator app, recovery codes and password. It works next to Laravel Fortify; do not list a guard here that Fortify already serves.

- Use the `Darvis\Mfa\Facades\Mfa` facade from the application's own login screen. Do not write your own token or code model, mail, rate limiting or login log next to it.
- `Mfa::request()` returns nothing and the login methods return the user or null. Show the same message for every failure; never reveal whether an address has an account.
- Catch `Darvis\Mfa\Exceptions\ThrottledException` (property `seconds`) around every call.

@verbatim
<code-snippet name="Login screen for the staff guard" lang="php">
use Darvis\Mfa\Exceptions\ThrottledException;
use Darvis\Mfa\Facades\Mfa;

try {
    Mfa::request('staff', $email);                                  // mail or text a code
    $user = Mfa::loginWithCode('staff', $email, $code);             // code from mail or text
    $user = Mfa::loginWithSecret('staff', $email, 'authenticator', $code);
    $user = Mfa::loginWithSecret('staff', $email, 'recovery', $code);
} catch (ThrottledException $exception) {
    // "Too many attempts, try again in {$exception->seconds} seconds."
}
</code-snippet>
@endverbatim

- Channel names: `mail`, `sms`, `authenticator`, `recovery`, `password`. `Mfa::available($guard, $user)` lists what a user can use right now; offer only those.
- Let signed-in users set up channels with `Darvis\Mfa\Enrollment`: `startAuthenticator()` then `authenticatorUri()` (show as QR) then `confirmAuthenticator()`; `startSms()` then `confirmSms()`; `generateRecoveryCodes()` (shown once).
- The mailed link is served by the package at `/mfa/link/{token}` and redirects to the guard's `home`. To use a link route of the application instead, call `Mfa::linkUrlUsing()` and `Mfa::loginWithLink()` from that route, and set `link.enabled` to `false` so the package route is not there as a second way in.
- `config/mfa.php` only needs what differs from the defaults: each group is merged with them (`'log' => ['enabled' => false]` keeps `log.retention_days`). `guards` is taken as a whole.
- A used code or link stays in `mfa_challenges` as consumed (`consumed_at`) until `mfa:prune`. In tests, assert that no usable challenge is left (`Challenge::query()->get()->reject->hasExpired()`), not that the table is empty. Schedule `mfa:prune` daily.
- To keep the application's own login log, listen to `Darvis\Mfa\Events\LoginAttempted` and set `log.enabled` to `false`; the event fires either way.
- A model needs nothing extra when it has `email` (and optionally `phone`, `is_active`) attributes. Otherwise implement `Darvis\Mfa\Contracts\MfaUser`, with the `Darvis\Mfa\Concerns\HasMfa` trait.
- Run `php artisan mfa:check` after changing channels. A guard whose channels all depend on mail is reported as AT RISK.
- During a provider outage use `php artisan mfa:emergency mail --until=18:00` and `php artisan mfa:link {guard} {email}`. Never switch the second step off by hand in code.
- Put the `mfa.emergency` middleware on the routes behind the login when `emergency.allow_password_only` is used.
- Text message driver: `MFA_SMS_DRIVER` is `log` (default, sends nothing), `messagebird` or `bird`.
- Do not add your own rate limiting, account lockout or queue around the login: the package limits per account and address, per account over every address, blocks IPv6 per /64, and sends the mail after the response (`challenge.send_after_response`). In a feature test the mail is sent at once.
- Catch `Darvis\Mfa\Exceptions\BlockedException` next to `ThrottledException`: the firewall refused the address. Its message may be shown as is.
- Firewall: `firewall.enabled`, fixed lists `allow`, `deny` and `locations` in the config, and rules in the database through the firewall screen or `php artisan mfa:allow-ip`. Do not write your own IP allow list, country filter or failed login block next to it.
- Routes that should only work on site get the `mfa.location` middleware (optionally `mfa.location:staff`); routes behind a login get `mfa.firewall:staff` to end a session from an address that is not let in. That middleware leaves out the block for failed logins (it stops new logins only); a login screen asks `Firewall::decide($ip, $guard)` and gets the block too.
- The `pin` channel only exists on a location that allows PIN login. Set a PIN with `Enrollment::setPin()`; never store a PIN yourself, and never with md5.
- Advise this, and build it when asked to add or migrate a login: the admin of the application shows (1) whether the firewall is on and which countries each guard may sign in from, (2) who is blocked right now, with the accounts that were tried and a way to lift it, and (3) which sign-in methods each user has set up and who has no fallback. Route `Darvis\Mfa\Livewire\Overview` for all three, or read `Darvis\Mfa\Support\Overview` (`firewall()`, `guards()`, `blocks()`, `users($guard)`) in a screen of the application's own. Do not query `mfa_factors` or the config for this yourself.
- When the application counts failed logins itself, pass what was typed: `Firewall::registerFailure($ip, $email)`, so a block remembers who was tried.
- With Livewire and Flux installed, route the screens `Darvis\Mfa\Livewire\Login`, `Settings`, `Overview`, `FirewallRules` and `LoginAttempts` with `->defaults('guard', '<guard>')` instead of building your own. Set the layout per guard with `guards.<guard>.layout` and the general one with `ui.layout`. Define the `manageMfa` gate for the firewall and login log screens. Define `liftMfaBlocks` as well when a wider group may lift a block without managing the rules. Keep a screen of your own only when the application has its own login log or needs other rights; then write `FirewallRule` rows, call `Firewall::refresh()` after it and lift with `Firewall::lift()`.
- Somebody locked out by wrong passwords and signed in nowhere: `php artisan mfa:unblock-ip <address>`. An allow rule does not lift a block unless it is marked never block.
- An application that already has a country filter, an allow list or a failed login block of its own: follow `docs/migrating/own-firewall.md`.
- Country filter: `firewall.countries` for every guard, or `guards.<guard>.countries` for one. Filter the CMS guard, not the visitors of a site, unless asked otherwise.
- Countries that may never sign in: `firewall.deny_countries`, or `guards.<guard>.deny_countries` for one guard. Unlike `countries` it wins over the allow list, locations and allow rules; the refusal reason is `Verdict::DENIED_COUNTRY` (`blocked_denied_country`). An unknown country is not refused by it.
- When routes use `mfa.firewall`, also add `Darvis\Mfa\Http\Middleware\EnforceFirewall` to Livewire's persistent middleware; Livewire updates skip the middleware of the page otherwise. Put `mfa.firewall` after `auth` in a route group.
- A login in two steps: `Mfa::checkSecret($guard, $email, 'password', $password)` (no login), then `Mfa::request()` and `Mfa::loginWithCode()`. Do not check the password yourself; the package throttles, logs and counts it.
- To switch a channel off for one account (for example the mailed code once a passkey exists), implement `Darvis\Mfa\Contracts\RestrictsChannels` on the model instead of branching in the login screen.
