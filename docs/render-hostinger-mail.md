# Email delivery with Hostinger (Render testing + Hostinger production)

Choose one delivery option for the live testing service `hrms-eev`
(`https://hrms-eev.onrender.com`). Final production is the Hostinger VPS,
where outbound SMTP is available — use the SMTP option there. Render
(testing) is described first because its free tier blocks SMTP. Render blocks SMTP port 25 for every service. Free web services also block outbound SMTP ports 465 and 587. Paid services can use ports 465 and 587, so they can send through Hostinger SMTP. See [Render's SMTP guidance](https://render.com/articles/can-i-send-email-over-smtp-from-render).

## Paid Render service: Hostinger SMTP

Set these variables in the Render service. Keep the mailbox password in Render's secret environment setting; never put it in source control or chat.

| Variable | Value |
| --- | --- |
| `MAIL_MAILER` | `smtp` |
| `MAIL_HOST` | `smtp.hostinger.com` |
| `MAIL_PORT` | `465` |
| `MAIL_SCHEME` | `smtps` |
| `MAIL_USERNAME` | The full Hostinger mailbox address |
| `MAIL_PASSWORD` | The mailbox password |
| `MAIL_FROM_ADDRESS` | The same managed mailbox address |
| `MAIL_FROM_NAME` | `E2V Workforce` |
| `INVITATION_URL` | Optional — blank derives `https://hrms-eev.onrender.com/activate-invitation` from `APP_URL` |

The app preserves an explicit `MAIL_MAILER=smtp` selection. If an older deployment still says `hostinger` but has no API token, it falls back to SMTP when the complete SMTP mailbox is configured. With `log` or `array`, production also selects SMTP when all SMTP settings are present (unless an API token is set, in which case it selects the API transport).

## Free Render service: Hostinger Mail API

Use the HTTPS API instead of SMTP because the free plan blocks SMTP ports:

| Variable | Value |
| --- | --- |
| `MAIL_MAILER` | `hostinger` |
| `HOSTINGER_MAIL_API_TOKEN` | A Hostinger Mail API token with access to the sender mailbox |
| `MAIL_FROM_ADDRESS` | The exact Hostinger mailbox address that sends mail |
| `MAIL_FROM_NAME` | `E2V Workforce` |
| `INVITATION_URL` | Optional — blank derives `https://hrms-eev.onrender.com/activate-invitation` from `APP_URL` |

`HOSTINGER_MAILBOX_RESOURCE_ID` is optional. If it is blank, the app reads the token's managed mailbox list and chooses the mailbox matching `MAIL_FROM_ADDRESS`. The mailbox password used by SMTP is not an API token.

### Exact setup steps (free Render service)

1. In Hostinger hPanel, open **Emails**, choose the sender domain, then
   **Agentic Mail → API access** in that domain's sidebar.
2. Create a token scoped to the sender mailbox (`MAIL_FROM_ADDRESS`).
   The token is shown only once — copy it immediately. Never paste it in
   chat, source control, or a screenshot.
3. In the Render dashboard, open the `hrms-eev` web service →
   **Environment**, and set `MAIL_MAILER=hostinger`,
   `HOSTINGER_MAIL_API_TOKEN` to the copied token, and
   `MAIL_FROM_ADDRESS` to the exact mailbox the token manages.
   Leave `HOSTINGER_MAILBOX_RESOURCE_ID` blank unless the token manages
   several mailboxes and auto-resolution picks the wrong one.
4. Save. Render redeploys automatically; wait until the deploy is Live,
   then verify as below with an invitation to a mailbox you control.

Until step 3 is done, mail cannot deliver on the free plan: SMTP ports
465/587 are blocked there, and the app reports `mail_not_configured`
instead of silently dropping messages.

## Verify delivery

After saving environment settings, redeploy the Render service so Laravel loads the new configuration. Create an invitation addressed to a mailbox you control. A successful provider response confirms acceptance by Hostinger; check the sender's Sent folder and the recipient's inbox and spam folder to confirm final delivery. If the app reports a delivery failure, review Render logs for the invitation transport error and reissue the pending invitation after correcting the setting.
