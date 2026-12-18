## What

Security hardening for the subscription and settings areas of the plugin.

| # | Area | Change |
|---|------|--------|
| 1 | My Account → Subscriptions | Customers can only view, pause, resume, or cancel their own subscriptions |
| 2 | Admin → Razorpay settings | API secret is no longer shown to admin users who only have view access |
| 3 | Admin settings & checkout pages | Form fields are safely escaped to prevent stored cross-site scripting |
| 4 | Admin → Subscription plans | Plan form is validated against the submitted values, so invalid (e.g. zero-amount) plans can't be created via a crafted link |

## Behaviour changes to review

- A customer opening someone else's subscription link now sees a "not found" page instead of the details.
- View-only admins see an empty API secret field; users with edit access are unaffected.
- No change for ordinary shoppers or for webhook processing.

## Tests

Manually verified: subscription ownership checks, settings page for view-only vs edit admins, plan form validation. No automated tests added (plugin has no test suite).

🤖 Generated with [Claude Code](https://claude.com/claude-code)
