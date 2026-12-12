# The menu's order carries who it is for and where it goes

2026-12-12 · the customer menu (`menu/`) · small change, front-end only

## Why

Today a guest taps **اطلب عبر واتساب** on one perfume and the shop receives the perfume's name and
nothing else — no idea who is asking or where it should go. The shop then has to ask for the address
and the phone by hand, in the chat, every time.

The owner wants the guest to give that up front, so the message that lands on the shop's phone is
complete. The shop reads it, replies "do you want it?", and on a yes ships it to the address already
in the message. No back-and-forth to collect details.

## What the guest does

1. Taps **أضف** on the sizes they want, from one perfume or several. One basket.
2. Taps the order button (on the bar, or **اطلب عبر واتساب** inside a perfume, which adds that size
   first and opens the same panel).
3. Fills in, in this order: **المدينة**, **العنوان**, **رقم الهاتف**.
4. Taps send. Their own WhatsApp opens, addressed to the shop, with the whole order written out.

## What the shop receives

```
مرحباً لطافة، أود طلب:

• خمرة — 100 ml × 1 — 45,000 د.ع
• اسد — 100 ml × 2 — 70,000 د.ع

المجموع: 115,000 د.ع

المدينة: دهوك
العنوان: مزي مول، قرب مطعم بياره
الهاتف: 0750 123 4567

https://lattafa-system.com/storage/products/…webp
```

## Goals

- The shop never has to ask for the address or the phone.
- The guest types their details once per phone, not once per order.
- The order reads in Arabic whatever language the guest was browsing in, as the single-perfume
  message already does.

## Non-goals

- No change to the wholesale catalogue (`catalogue/`), which has its own basket and its own prices.
- No change to the POS, stock or the delegates' app.
- No database change. Nothing new is stored on the server.

## Anti-goals — what would make this a failure

- A guest who wants to ask a quick question finding themselves in a form they cannot get out of.
- The basket emptying itself before the guest has actually sent anything.
- The shop receiving an order with no way to reach the sender.

## Constraints

- A `wa.me` link carries text only. It cannot attach a file and cannot be made to send itself — the
  guest always presses send in WhatsApp, and can edit the text first. So the details arrive as a
  message to confirm, not as data to trust. That suits the flow, which confirms anyway.
- WhatsApp previews one address at a time, so a photo can only be shown for a single-perfume order.
- The menu works offline from a saved copy; nothing here may depend on the network.

## Approaches

**A — the basket becomes the WhatsApp order. (chosen)** One basket, the one that is already there.
Its form asks city, address and phone instead of shop name and phone, and its send button opens
WhatsApp instead of posting to the server. The per-perfume WhatsApp button leads into the same
panel. One basket, one order path, nothing for a guest to choose between.

**B — a second basket, only for WhatsApp.** The orders list keeps working for shops and delivery
guests get their own separate basket. Rejected: two baskets and two order buttons on one menu is
confusing for the guest, and the owner said everything should come through WhatsApp.

**C — send to WhatsApp and record the order on the server too.** The guest sees the same thing, but
the order is also saved so delegates still see it. Rejected by the owner on 12 December: they want
WhatsApp only.

## The decisions, as made

- **Fields and their order:** المدينة, then العنوان, then رقم الهاتف. The owner listed these three.
  No name field — the owner left it out when asked.
- **Everything through WhatsApp.** The menu stops posting to `/api/v1/orders`. Orders already in the
  list stay there and are still worked as before; the route itself is left in place and simply stops
  being called from the menu.
- **Details are remembered on the guest's phone** alongside the basket, so a returning customer taps
  once. My call, for the same reason the basket is already kept.
- **The basket is not emptied by sending.** WhatsApp may not open, or the guest may not press send,
  and an emptied basket would lose the order with nothing to show for it. After the link opens, the
  panel offers to empty it. My call, from the anti-goal above.
- **The photo rides along only for a single-perfume order**, as it does today. With several perfumes
  there is nothing sensible for WhatsApp to preview. My call.
- **Prices follow the menu's own setting.** Where the shop has hidden prices, the lines and the total
  are left out and the order just names the perfumes and sizes. My call, matching what the
  single-perfume message already does.
- **Validation:** city and address must not be blank, and the phone must hold at least six digits —
  the same rule the form already applies to a phone. Anything else is the shop's to sort out in the
  chat.

## Left to the builder

- Where exactly the remembered details live (one key beside the basket's, most likely).
- Whether the panel's three fields reuse `OrderBar`'s existing field styling or are lifted into a
  small shared piece.
- The Arabic and English wording of the new labels, errors and the sent note, following the voice of
  the strings already in `menu/src/i18n.ts`.
