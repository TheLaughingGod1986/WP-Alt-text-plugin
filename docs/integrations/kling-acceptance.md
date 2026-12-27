# Experimental image generation integration: acceptance gates

Reference: [Kling public MCP guide](https://kling.ai/app/mcp/guide) and [WordPress plugin guidelines](https://developer.wordpress.org/plugins/wordpress.org/detailed-plugin-guidelines/).

This draft is intentionally not connected to the plugin bootstrap and must not be released. No external calls are made merely by installing or activating the plugin.

## Current slice

- Pure PKCE/state and UUIDv7 helpers, provider argument construction and explicit submission-state gate.
- Safe WordPress image import primitive. The allowed CDN host list is intentionally empty until observed and verified in QA; no user-provided URL, credentials, redirects, or signed URL logging. Validate the provider response and ownership before calling the importer.
- Unit tests cover the pure contract; the importer still requires isolated WordPress tests.

## Remaining acceptance gates

1. Use an isolated HTTPS WordPress test site and a test account. Register the exact callback dynamically with the provider; bind state/verifier to user, site and short expiry; consume state atomically. Use an established MCP/OAuth client or audited transport with JSON/SSE and negotiated protocol/session support. Encrypt per-user tokens at rest using site-local key material, refresh safely and revoke/disconnect. Do not log tokens or raw responses.
2. Explicit opt-in, provider terms/privacy links and separate credit disclosure before any provider request. Discover tools and current model argument schema; validate required fields, enums and conditions; confirm one image and verify balance/cost before dispatch. No hardcoded model IDs.
3. Persist a unique local operation with an atomic new-to-dispatching transition before the chargeable call. Store the returned generation ID on success; an ambiguous submission is not automatically replayed. Poll only the same known task with bounded backoff; distinguish moderation, credits, bad parameters and temporary outages. Never fabricate status or retry a new charge on timeout.
4. Verify actual CDN hosts and response shape. Import only the authenticated user's completed task with explicit user action; atomic local import lock and stored attachment ID. Test actual PNG/JPEG/WebP, rejected redirects/private destinations, oversized and malformed payloads, expired URLs, repeated import and permissions.
5. Route the imported attachment to the existing ALT library/review action with separate explicit OpptiAI generation authorization; verify saved attachment metadata and existing quota controls, including behavior when existing Autopilot is enabled.
6. Desktop/mobile, keyboard and screen-reader QA, WordPress Plugin Check, privacy and external service readme disclosures, clean ZIP diff, full regression. Do not include this draft in any public plugin release until acceptance is complete.

No partner credentials, private email correspondence, account details or signed URLs belong in source, fixtures, screenshots or logs.

## OAuth and read-only transport prototype

The fixed-origin adapter now validates Kling's resource and authorization metadata, performs public-client dynamic registration, creates a PKCE authorization URL with the resource indicator, exchanges a state-matched code, refreshes tokens (including rotation), and supports revocation. None of these methods are registered as WordPress routes. Server-side registration persistence, encrypted user/site-bound token storage, one-time state consumption, session binding, locking, and explicit opt-in still must be implemented before the OAuth workflow can run in a browser.

The read-only MCP adapter supports the 2025 handshake-based protocol with JSON and complete bounded SSE responses. It negotiates a supported protocol version, forwards the provider session ID and headers, and only allows capability discovery, balance lookup and task queries. The later stateless MCP protocol is not yet supported. Validate the actual server protocol and tool result schema in isolated authenticated QA; an unsupported server version is a stop condition. Stream interruptions, HTTP errors and RPC errors fail closed; server-request interactions and stream resumption are not implemented. There is deliberately no chargeable tool dispatch. Unit tests use entirely synthetic responses and never contact Kling.

Reference: [2025-11-25 MCP transport](https://modelcontextprotocol.io/specification/2025-11-25/basic/transports), [authorization](https://modelcontextprotocol.io/specification/2025-11-25/basic/authorization), [Kling resource metadata](https://kling.ai/.well-known/oauth-protected-resource/mcp/plugin) and [authorization metadata](https://kling.ai/auth/.well-known/oauth-authorization-server).
