# AGENTS.md — Magento 2 plugin (`amwal/payments`)

Canonical repo: `amwal-tech/amwal-magento`.

## Role in the Amwal payment lifecycle

Merchant plugin for Magento 2: checkout button, order creation, RSA `x-signature` verification of merchant webhooks. Its local test environment is the workspace folder `../magento/` (Magento 2.4.7 Docker stack, not a git repo).

## Build / lint / test (dev/test config only)

```bash
# inside the ../magento/ test stack, from this module's folder:
../../bin/phpunit -c phpunit.xml.dist
```

**Safe config:** the `../magento/` test stack. Details: [../amwal-ai-master/.claude/rules/repo-rules.md#amwal-magento](../amwal-ai-master/.claude/rules/repo-rules.md#amwal-magento).
Never `ENVIRONMENT=prod`, `ENV=prod`, `MODE=PROD`, `NODE_ENV=prod`, `npm run prod`, `env/env.config.prod.js`, a prod
`.env`, `.env.production` or a production image. Check which config is loaded before running anything.

## Repo rules

In the master, so a rule change needs no commit here: [../amwal-ai-master/.claude/rules/repo-rules.md#amwal-magento](../amwal-ai-master/.claude/rules/repo-rules.md#amwal-magento).

## Shared Amwal context (read before planning)

This repo is part of the Amwal polyrepo. The shared rules and system facts live in the sibling folder
`../amwal-ai-master/` (clone `amwal-tech/amwal-ai-master` next to this repo):

- [../amwal-ai-master/AGENTS.md](../amwal-ai-master/AGENTS.md) — system overview, repo index, non-negotiable payment rules
- [../amwal-ai-master/.claude/rules/payment-feature-lifecycle.md](../amwal-ai-master/.claude/rules/payment-feature-lifecycle.md) — workflow and required tests for every feature
- [../amwal-ai-master/.claude/rules/gateway-source-of-truth.md](../amwal-ai-master/.claude/rules/gateway-source-of-truth.md) — who may change a payment status, and how a feature joins the flow
- [../amwal-ai-master/docs/ai-context/contracts/](../amwal-ai-master/docs/ai-context/contracts/) — webhook, queue, Odoo and frontend contracts
- [../amwal-ai-master/.claude/rules/unused-code.md](../amwal-ai-master/.claude/rules/unused-code.md) — unused code is removed unless the developer keeps it
- [../amwal-ai-master/.claude/rules/repo-rules.md](../amwal-ai-master/.claude/rules/repo-rules.md) — this repo's own rules and safe-config details (section named after the repo)
- [../amwal-ai-master/.claude/rules/workspace-rules.md](../amwal-ai-master/.claude/rules/workspace-rules.md) — team-wide workspace rules (ORM-only DB changes, attributes, Metabase read-only, never commit unasked)

## Before every commit

- [ ] **Contracts**: every API, webhook, queue or Odoo payload this change touches is still compatible with
      `../amwal-ai-master/docs/ai-context/contracts/` (or versioned next to the old one, with the contract updated).
- [ ] **Full tests** of this repo pass with dev/test config (command above); payment changes also run the suites the
      lifecycle rule names. Failing or skipped tests are reported, never hidden.
- [ ] **No new unused code**; kept unused code carries
      `KEEP (unused): <reason> — kept at the request of <developer name>, <YYYY-MM-DD>`.
- [ ] **AI-master audit** run for this repo (`bash ../amwal-ai-master/scripts/audit_ai_master.sh --repos <this repo>`, procedure in
      `../amwal-ai-master/.claude/skills/ai-master-audit/SKILL.md`): automatically when the feature is complete and its tests pass,
      otherwise ask "Can we run the AI-master audit now?".
- [ ] Nothing committed or pushed unless the developer asked.
