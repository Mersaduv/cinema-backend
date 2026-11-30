# ADR 0001 — Realtime transport for Cinema TV Virtual Remote

**Status:** Accepted (Reverb primary); **interim transport = authenticated HTTP command queue + TV poll** until IIS WSS is proven  
**Date:** 2026-11-30  
**Updated:** 2026-11-30 (Phase 6)  
**Related:** Virtual Remote pairing, TV SPA (`cinema-tv`), Next.js `/remote`

## Context

Cinema.af needs a server-mediated realtime channel so a phone remote can control a TV session (navigation + player commands).

Existing facts from Phase 0:

- Frontend already depends on `pusher-js` and has a Reverb-oriented client helper (`cinema-front/app/lib/broadcast/content-processing.ts`).
- Backend does **not** currently install `laravel/reverb`; `BROADCAST_CONNECTION=log`.
- Production host is Windows IIS + NSSM Next + Laravel on `:8005` (`Housting.local.md`).
- Local Redis port `6379` was closed during discovery.
- TV browsers may be Chromium 53–90 class; native WebSocket availability must be verified on hardware.

## Options

### Option A — Laravel Reverb (Pusher protocol)

Pros:

- Fits Laravel broadcasting model and private channel auth.
- Aligns with existing `pusher-js` scaffolding on the frontend.
- Keeps authorization on Laravel (preferred command flow in the product brief).

Cons:

- Needs a supervised long-running process on Windows.
- IIS must proxy WSS correctly (not documented yet in hosting notes).
- Redis is recommended for scaling; not proven on this host yet.

### Option B — Node.js + Socket.IO

Pros:

- HTTP long-polling fallback can help restricted networks.
- Mature TV/mobile examples exist in the industry.

Cons:

- Extra service and dual stack with Laravel.
- Auth still must be mediated by Laravel; easy to accidentally trust the socket alone.
- Does not reuse the existing Pusher-oriented client code.

### Option C — Native WebSocket only (custom)

Pros:

- Smallest client for old TVs.
- Easy to spike (done in Phase 1 diagnostic).

Cons:

- Must reinvent channel auth, heartbeats, and fan-out.
- Higher maintenance than Reverb/Pusher protocol.

## Decision

**Primary choice: Option A (Laravel Reverb)** for production architecture.

**Phase 1 spike uses Option C (native WebSocket echo)** only to prove:

- WebSocket API presence
- connect / message / close
- reconnect backoff
- unauthorized close codes

If IIS WSS or old TV clients fail Reverb/Pusher protocol tests in later phases, fall back to **Option B (Socket.IO)** with Laravel remaining the command authorization boundary (remote posts command to API → server emits to TV).

WebRTC DataChannel is explicitly **out of scope** for v1.

## Consequences

1. Install/configure Reverb only after Phase 1 approval and a Windows service plan.
2. Keep server-mediated command API (`POST /api/remote/.../commands`) even when sockets exist.
3. TV and Remote credentials remain separate from viewer Sanctum login tokens.
4. Compatibility matrix and physical TV results can overturn this ADR.

## Test evidence (Phase 1)

See:

- `cinema-tv/` diagnostic app
- `cinema-tv/docs/phase1-compatibility-matrix.md`
- `cinema-tv/docs/phase1-test-results.md`
