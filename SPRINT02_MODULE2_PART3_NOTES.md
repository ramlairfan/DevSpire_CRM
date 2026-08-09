# Sprint 2 — Module 2 — Part 3: Scope Note

## What this part actually implements

The original brief for Part 3 assumed a Customer Portal, a Helpdesk/Ticket
module, and real outgoing email (SMTP) already existed in the codebase.
None of the three exist in this project as delivered through Part 2:

- There is no Customer Portal controller/view.
- There is no Helpdesk/Ticket module.
- Outgoing "email" has always been a stub: every send point
  (`TenantService::logWelcomeEmail`, `TenantSuspensionService`'s
  suspend/reactivate notices, `WorkspaceInitializationService::logSetupCompleteEmail`,
  `ReminderService::stubEmailReminder`) just inserts a row into
  `email_log`. There is no `mail()` call and no SMTP integration anywhere.

Building a Customer Portal or Ticket module to have somewhere to render
branding would be new-feature work outside Part 3's own scope rules
("Do NOT implement anything outside this scope," "Do not add new
branding features," "Do not implement any Sprint 3 functionality").

## What was implemented instead

Everything in Part 3 that maps to something real in the current codebase:

- Centralized tenant-branding application for every outgoing "email":
  `TenantBrandingService::applyBrandingToEmail()`.
- All four existing email_log stub writers now go through it, so the
  workspace name, support email, and reply-to email are applied
  consistently instead of each service duplicating branding logic.
- The effective Reply-To address is computed (configured
  `reply_to_email`, falling back to a documented default when unset)
  and returned by the same call, ready for a future real mailer to use
  as the Reply-To header. No SMTP was implemented — this only prepares
  the value.
- Graceful defaults: if a tenant's branding is missing, empty, or (in
  older data) unreadable, the email is still generated as before with
  DevSpire's own defaults — nothing throws or breaks.

## Deferred (would require new modules, out of Part 3's scope)

- Branding in a Customer Portal — no such portal exists yet.
- Branding on customer-facing ticket pages — no ticket/helpdesk module
  exists yet.
- Attaching the tenant logo to emails — no email template/renderer
  exists to attach it to; the stub is plain text.
- Actually setting a Reply-To header on a sent email — no mailer exists
  to send through; the value is computed and available for whenever one
  is added.

These should be raised with the team/SRS owner rather than built here,
since implementing them now would mean creating Customer Portal and
Helpdesk modules from scratch — Sprint 3+ scope.
