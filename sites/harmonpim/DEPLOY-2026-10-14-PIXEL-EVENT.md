# OpenAI conversion event

Added oaiq("measure", "appointment_scheduled", { type: "customer_action" }) to the existing confirmed form-success flow for contact and conversation forms. Uses the consumed, ten-minute session receipt, with inline fallback when session storage is unavailable. No form values sent to the pixel. Existing Google tracking and consent behavior unchanged.

Tests: both forms; exact event name and payload; one event per success; zero on validation/server/network errors, direct thank-you visits, expired receipts and refresh; retries, duplicate submit, late consent and blocked storage. All passed with mail and analytics intercepted.

Deployment: 19 HTML script references, site.js and new hashed JS. Backup: /srv/backups/harmon-www/before-openai-event-20261014T193844Z.tar.gz
SHA-256: 82b339ca21ae61c28e1ea590edc09dcd2ae69f83c98ca18516e3ee50a46d6f73
All unrelated files and protected configuration unchanged; container not restarted. Public HTTP and content hashes verified. Artifacts: /tmp/harmon-oai-event-20261014/
