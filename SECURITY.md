# Security policy

Please do not disclose vulnerabilities in a public issue. Report them privately
through GitHub Security Advisories in `push-in/pam`, with a minimal
reproduction, the affected versions and the expected impact.

Only the latest pam-codeigniter release receives fixes. Keep PAM, PHP and
`codeigniter4/framework` on patch releases that still get security fixes.

State that leaks from one request to the next in the same worker (a signed-in
user, a session, request input) is a vulnerability: report it privately.
