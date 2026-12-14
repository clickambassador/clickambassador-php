# Security

Report a vulnerability in this package or in the Click Ambassador API to **security@clickambassador.com**.
Please do not open a public issue for it. Include what you found, how to reproduce it and the version you used;
we answer within three working days.

Never put an API token in an issue, a pull request or a log. If a token leaked, revoke it at once
(`$client->tokens->revoke($id)` or the Developers page of the dashboard) and create a new one.

Releases are built by GitHub Actions and carry a build-provenance attestation. Verify a downloaded archive with:

```sh
gh attestation verify clickambassador-php-0.1.2.zip --repo clickambassador/clickambassador-php
```
