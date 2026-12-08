# CICS Laan demo UI design

Use the requester’s reservation detail page as the visual reference for **Equipment return** and **Equipment loan closure**. When the presenter switches accounts, the borrower and custodian should recognize the same reference, quantities, and loan status. [Requester detail](resources/views/reservations/show.blade.php) · [Role-based dashboard](resources/views/dashboard.blade.php)

## Demo theme

Use a light theme with Figtree and the existing Tailwind palette.

| Use | Color | Application |
|---|---|---|
| Dashboard and availability pages | Warm white `#FAF9F6` and charcoal `#232421` | Serif page headings, thin rules between actions, and indigo keyboard focus outlines. |
| Primary actions and links | Indigo `#4338CA` (indigo-700) | White text on filled buttons. Use indigo link text and focus outlines on light surfaces. |
| Page and cards | Light gray `#F3F4F6` (gray-100) and white `#FFFFFF` | Gray page background, white cards with subtle borders. |
| Main text | Charcoal `#111827` (gray-900) | Headings, form labels, and quantities on light surfaces. |

Keep the words visible wherever color signals a decision. Use green for **Approved**, amber for **Pending approval**, and red for **Rejected** and validation errors. Use neutral gray for **Open**, **Closed**, and **Queued for sending**.

## Shared layout and language

- Keep the app header and existing back link. Give the page one heading. Identify the equipment and borrower before the form, with the reservation reference and occurrence together. Long references should wrap.
- Use a labelled quantity grid with visible zeros and aligned digits. Give the current step one prominent button and use links for secondary actions.
- On a phone, stack the loan summary, entry or preview, then actions. On desktop, group related counts side by side. Use visible field labels and keyboard focus. Place errors by the affected field or action, announce save confirmations, and give each status badge a text label.

| Label | What it tells the user | Example from the demo |
|---|---|---|
| **Reservation status** | The decision on the request | **Approved** remains visible on the borrower’s page after closure. |
| **Loan status** | Whether equipment has been checked out and the loan is open or closed | **Open** with **0 outstanding** means all units were received and the custodian still needs to close the loan. |
| **Email delivery** | How far a particular notice has progressed | **Loan closed** names the notice. **Queued for sending** is its delivery state. **Accepted by mail service** records transport acceptance. |

## My reservations

Lead each history row with the room or equipment name. Show the full reference beneath it and keep both in one link to the reservation detail. Include the requested quantity for equipment, a text badge for the reservation decision, and the submission time in Manila. Stack these details on small screens.

## Affiliation memberships

Use **Staff → Memberships** to open the pending, confirmed, or withdrawn list. On **Add membership**, administrators can search all accounts by part of a name or email address. Each result shows the full email so people with the same name can be distinguished. Adding a membership creates a pending record. The administrator reviews the account and affiliation before recording a decision.

Display confirmation and withdrawal dates in Manila time in both the current record and its history. Store the original timestamps in UTC.

## Equipment return

1. Lead with **Outstanding quantity**. Keep released, returned in good condition, returned damaged, and the Manila due time together. Units reported missing are included in outstanding. Guide staff with recovery access to **Recover missing equipment** when receiving those units.
2. Under the summary, collect the good and damaged quantities for **this receipt** and the condition notes. **Preview return** shows those entries alongside **Outstanding after this return**. Keep **Enter different quantities** available.
3. Save only after the custodian checks the confirmation and selects **Record equipment return**. When the final unit is received, show zero outstanding and **Open**. Show **Review loan closure** to staff with closure access. [Return view](resources/views/equipment-returns/show.blade.php)

## Equipment loan closure

Put **Loan status**, **Outstanding quantity**, and **Unresolved condition issues** together above the action. Use the existing server-side permissions and assignments for this pool. A borrower’s own loan requires another authorized custodian.

| Loan state | What the custodian sees and can do |
|---|---|
| Open with units outstanding or unresolved issues | Show each blocking count and explain what remains to receive or resolve. |
| Open with both counts at zero | Offer **Preview loan closure**. Show the confirmation checkbox, **Close equipment loan**, and **Back to review**. |
| Closed | Show **Closed** and the closure date and time in Manila. |

The closure and damage-resolution screens share a template. Keep the repair form and its permissions intact when styling the closure flow. [Closure and damage-resolution view](resources/views/equipment-loan-resolution/show.blade.php)

## Demo review

With three laptops released, receive one good unit, then the remaining two. The borrower should see **2 outstanding**, then **0 outstanding** with the loan still **Open**. After explicit closure, check for **Approved**, **Closed**, and the **Loan closed** notice. For the blocked case, receive the final unit damaged and check that the unresolved issue explains why closure must wait.

In the full classroom workspace, Requirements v1.7 and Design v0.6 govern the workflow. The equipment wireframes illustrate the return sequence. [SDLC document index](../DOCUMENTS.md) · [Equipment wireframe walkthrough](../wireframes/equipment-reservation/README.md)
