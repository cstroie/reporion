# Security policy

Reporion stores medical documents, so please report vulnerabilities privately.

**Do not open a public issue.** Use GitHub's
[private vulnerability reporting](https://github.com/cstroie/reporion/security/advisories/new)
for this repository.

Particularly relevant: anything that exposes `data/` or `conf/` over HTTP, lets an anonymous or
unentitled caller read a non-public page (search, tree, sitemap, feed, API), leaks a patient path
or name into a log, URL, audit line or AI prompt, or alters a signed revision.

## Two-step sign-in

Accounts may turn on a TOTP code after the password (Profile → Two-step sign-in); an instance can
require it with `auth.require_2fa`. The QR code is drawn in the browser, so the secret goes to no
other server; it is stored encrypted in the account. Recovery codes are shown once and each works
once. Trusted browsers skip the code for 30 days and can be removed one by one or all at once;
wrong codes are throttled and audited. Bearer and MCP tokens are not asked for a code.
A lost phone is handled by a recovery code, an owner's reset (Admin → Users), or
`bin/reporion user:2fa-reset`. Weaknesses in any of this are in scope for a report.

Please never include real patient data in a report. The project is pre-alpha; only the latest
`main` is supported.
