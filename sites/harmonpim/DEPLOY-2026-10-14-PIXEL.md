# OpenAI pixel installation

Installed the user-supplied pixel B786cZrd3pzzcensaYuR8b with debug:true once per HTML head, immediately after charset, on all 19 pages including 404 and thank-you. Build generation persists the change. No additional conversion-event code was requested or added. The supplied SDK initializes immediately; existing Google consent logic was not modified.

CSP allows only the exact inline bootstrap SHA-256, https://bzrcdn.openai.com for scripts, and https://bzr.openai.com plus https://bzrcdn.openai.com for connections. No unsafe-inline script allowance.

Validated the Caddy configuration before applying. Only the marketing container was restarted. All production file hashes outside the 19 HTML pages were preserved, including Google measurement, Bing verification, and mail.php.

Backup: /srv/backups/harmon-www/before-openai-pixel-20261014T193625Z.tar.gz
SHA-256: bc5fb0a6a71a14a4bb244264f056e29a871fb3502c34fbc9c533601aca01aeeb
Artifacts: /tmp/harmon-oai-pixel-20261014/

Tests: one bootstrap and SDK request, captured event request, no pixel CSP violation. Measurement requests intercepted during tests rather than sent. Public HTML hashes and response CSP checked on all pages.
