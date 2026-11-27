# Team Ecomify AI Connector: directory listing kit

Copy-paste material for the Claude connector directory (claude.ai/directory/manage)
and the ChatGPT app submission.

## Basics

| Field | Value |
|---|---|
| Name | Team Ecomify |
| Server URL | `https://mcp.teamecomify.com/mcp` |
| Transport | Streamable HTTP (JSON responses) |
| Authentication | None (public, no login) |
| Website | https://teamecomify.com |
| Setup / documentation | https://teamecomify.com/connect-ai/ |
| Privacy policy | https://teamecomify.com/ai-connector-privacy/ (publish the draft first) |
| Support | https://teamecomify.com/contact/ · WhatsApp +1 (941) 305-0102 |
| Icon | `team-ecomify-icon-512.png` (also 256 px) |
| Category | Business / Marketing / E-commerce |

## Tagline (short, under 60 characters)

Free Amazon PPC & listing audits from an expert agency

## Short description (1-2 sentences)

Get quick Amazon PPC and listing audits, ranked fixes with estimated dollar impact,
and expert help from Team Ecomify, an Amazon & Walmart account management agency,
right inside your AI chat.

## Long description

Team Ecomify helps Amazon, Walmart, Shopify, TikTok Shop and eBay sellers grow.
With this connector you can:

- **Audit your Amazon PPC** from your own numbers: ACoS, TACoS, ROAS, CTR, CPC,
  conversion rate and break-even ACoS, with issues ranked by estimated monthly
  dollar impact and clear fixes.
- **Audit your Amazon listing**: a 0-100 score and prioritized fixes for title,
  bullets, images, video, A+ content, reviews and keyword placement.
- **Learn how Team Ecomify works**: PPC management, listing optimization, account
  management, account reinstatement, Walmart, Shopify, TikTok Shop, eBay and LLC
  formation, plus client case studies.
- **Request a free consultation** with the team, only when you choose to share your
  contact details.

No login or Amazon account access is required. Audits use only the numbers and text
you share in the chat.

## Example prompts

1. "Audit my Amazon PPC: last 30 days I spent $3,000 for $7,000 in ad sales, total sales $15,000, target ACoS 25%."
2. "Here is my Amazon listing title and bullets. Score it and tell me what to fix first."
3. "My Amazon seller account was suspended. How does Team Ecomify handle reinstatement?"
4. "What does Team Ecomify do for Walmart Marketplace sellers?"
5. "Book a free consultation with Team Ecomify about my PPC."

## Tools

| Tool | Title | Annotations |
|---|---|---|
| `list_services` | List Team Ecomify services | readOnly |
| `get_service_details` | Get service details | readOnly |
| `get_company_info` | About Team Ecomify, case studies & contact | readOnly |
| `ppc_quick_audit` | Amazon PPC quick audit | readOnly |
| `listing_quick_audit` | Amazon listing quick audit | readOnly |
| `submit_consultation_request` | Request a free consultation | not readOnly, not destructive, openWorld (sends the user's details to the team, only with `consent: true`) |

## Test notes for reviewers

- No account or credentials needed: add the URL as a custom connector and try the example prompts.
- `submit_consultation_request` sends a real email to the team; reviewers can use a test
  name/email and write "TEST" in the message.
- Pricing is intentionally never quoted; the connector offers a free consultation instead.
