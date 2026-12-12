# OAuth Provider

Turns Flarum into an OAuth 2.0 authorization server and OpenID Connect provider, so other applications can let users sign in with their forum account and act on their behalf with the scopes they consent to.

## Running behind a reverse proxy

Dynamic client registration (`/oauth/register`, 10 registrations per hour) and client metadata document fetches (20 per hour) are rate limited per client IP address. Flarum takes that address from `REMOTE_ADDR` and does not read `X-Forwarded-For` itself.

Behind a reverse proxy, load balancer or CDN, `REMOTE_ADDR` is the proxy's address unless the web server is told otherwise: every client then shares one rate limit bucket, and a single client can use it up for everyone. Configure the web server to restore the client's address from the forwarding header **sent by your own proxies only**, for example:

- nginx: `set_real_ip_from <proxy address or range>;` and `real_ip_header X-Forwarded-For;` (`ngx_http_realip_module`)
- Apache: `RemoteIPHeader X-Forwarded-For` and `RemoteIPTrustedProxy <proxy address or range>` (`mod_remoteip`)

Never trust the header from any address: clients could then choose their own address and escape the limits.

## Keys

The RSA key that signs access and ID tokens, and the key that encrypts authorization codes and refresh tokens, are generated on first use and stored in the database (`oauth_provider_keys`), which every server behind the forum shares. They are never settings, which are sent to admins' browsers. Losing them invalidates every issued token, so they belong in the database backups.

To keep the keys out of the database, for example in a secrets manager, set them in `config.php`, where they take precedence:

```php
'oauth_provider' => [
    'signing_key' => getenv('FLARUM_OAUTH_SIGNING_KEY'),
    'encryption_key' => getenv('FLARUM_OAUTH_ENCRYPTION_KEY'),
],
```

`php flarum oauth:keys:generate` prints new keys in that form, and `php flarum oauth:keys:export` the keys in use, so moving those invalidates no token. An entry that is set but empty, such as an environment variable that isn't set, is an error rather than a fallback to the database. Once every server has the keys in `config.php`, `php flarum oauth:keys:delete-stored` deletes the copies in the database.

`php flarum oauth:keys:rotate` replaces the stored keys. What the replaced keys issued stays valid until it expires: the replaced signing key is published for two more hours (access and ID tokens last an hour), and the replaced encryption key kept for 32 days (refresh tokens last a month). `--revoke-replaced` invalidates it at once, for keys that may have leaked; applications that check tokens themselves accept them until they fetch the JWKS again. New tokens name the new key at once, so applications that cache the JWKS must fetch it again when a token names a key they don't know, as most OpenID Connect libraries do.

To rotate keys set in `config.php`, keep the replaced ones in `previous_signing_keys` for two hours and in `previous_encryption_keys` for 32 days. Where servers pick up a new `config.php` one at a time, first add the new keys to `previous_signing_keys` and `previous_encryption_keys` on every server, then make them the keys in use. `php flarum oauth:keys` shows where the keys come from.

Forums upgrading from an earlier beta keep their keys: they are copied from `storage/oauth-provider/` to the database by the first server to use them, so where only some servers have that directory, let one of those serve the first OAuth request after the upgrade. Keep the directory until every server runs this version, since servers still on the earlier version read it, then delete it. Tokens issued before the upgrade name no key, and some applications check those against the first key in the JWKS only: wait an hour after upgrading before the first rotation.
