# WhatsApp delivery orders — implementation plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** The menu's basket becomes a WhatsApp delivery order that asks the guest for their city, address and phone, so the shop receives a complete order and only has to confirm it.

**Architecture:** The basket already exists (`menu/src/order.ts`, `OrderBar.tsx`) and already posts to the server. The order module gains a remembered `Delivery` record and a `basketMessage()` builder; the panel swaps its three fields and its send action; the perfume sheet's WhatsApp button stops being a link of its own and joins the same panel. `placeOrder` and the strings only it used are retired.

**Tech Stack:** React 18, TypeScript, Vite, Zustand (for `useUI` only), Vitest + Testing Library, Tailwind v4.

**Spec:** `docs/superpowers/specs/2026-12-12-whatsapp-delivery-orders-design.md`

## Global Constraints

- The order message is written in **Arabic** whatever language the guest browsed in — the shop reads Arabic. Perfume names use `name.ar || name.en`.
- Field order in the panel and in the message: **المدينة، العنوان، رقم الهاتف**. No name field.
- Nothing is sent to the server. The menu must stop calling `POST /api/v1/orders`.
- Sending must never empty the basket. Emptying is a separate, explicit tap.
- The photo address is appended only when the whole order is one perfume.
- Where `menuSettings(data).showPrices` is false, no price and no total appear.
- Everything must work from the menu's saved offline copy — no network call in this flow.

## Review Focus

1. **Prices hidden** (`showPrices: false`) — the message names perfumes and sizes only, with no line prices and no total. *(test in Task 2)*
2. **A size that has left the menu** since it went in the basket — it is not listed, and when nothing is left the order cannot be sent. *(test in Tasks 2 and 3)*
3. **A phone typed in Arabic-Indic digits** (`٠٧٥٠ ١٢٣ ٤٥٦٧`) — accepted, because that is how many guests here type. `/\D/` does not match them. *(test in Task 3)*
4. **localStorage refused** (private browsing) — reading and saving the details must not throw; the visit still works. *(test in Task 1)*
5. **A long order or a long address** — the `wa.me` link is still built and opened, with Arabic and newlines encoded. *(test in Task 2)*

---

### Task 1: The guest's delivery details, remembered on their phone

**Files:**
- Modify: `menu/src/order.ts` (add beside the basket store, which already shows the pattern at lines 13–31)
- Test: `menu/src/order.test.ts`

**Interfaces:**
- Consumes: nothing.
- Produces: `interface Delivery { city: string; address: string; phone: string }` and `const delivery: { read(): Delivery; save(d: Delivery): void }`. `read()` returns `{ city: '', address: '', phone: '' }` when nothing is stored or the stored value is unusable.

- [ ] **Step 1: Write the failing tests** in `menu/src/order.test.ts`

```ts
describe('the delivery details the guest gave last time', () => {
  beforeEach(() => localStorage.clear())

  it('starts empty, and comes back as it was saved', () => {
    expect(delivery.read()).toEqual({ city: '', address: '', phone: '' })
    delivery.save({ city: 'دهوك', address: 'مزي مول', phone: '0750 123 4567' })
    expect(delivery.read()).toEqual({ city: 'دهوك', address: 'مزي مول', phone: '0750 123 4567' })
  })

  it('ignores a stored value it cannot use', () => {
    localStorage.setItem('lattafa-menu-delivery', '{"city":42}')
    expect(delivery.read()).toEqual({ city: '', address: '', phone: '' })
    localStorage.setItem('lattafa-menu-delivery', 'not json')
    expect(delivery.read()).toEqual({ city: '', address: '', phone: '' })
  })

  it('survives a phone that refuses to store anything', () => {
    const setItem = vi.spyOn(Storage.prototype, 'setItem').mockImplementation(() => { throw new Error('denied') })
    const getItem = vi.spyOn(Storage.prototype, 'getItem').mockImplementation(() => { throw new Error('denied') })
    try {
      expect(() => delivery.save({ city: 'a', address: 'b', phone: 'c' })).not.toThrow()
      expect(delivery.read()).toEqual({ city: '', address: '', phone: '' })
    } finally { setItem.mockRestore(); getItem.mockRestore() }
  })
})
```

- [ ] **Step 2: Run them and watch them fail**

Run: `npx vitest run menu/src/order.test.ts`
Expected: FAIL — `delivery` is not exported.

- [ ] **Step 3: Add `Delivery` and `delivery` to `menu/src/order.ts`**

Store under the key `lattafa-menu-delivery`. Follow the basket's own guarded `try/catch` style (lines 17–31): a read that throws or yields anything but three strings gives the empty record; a write that throws is swallowed, as the basket already notes for private mode.

- [ ] **Step 4: Run them and watch them pass**

Run: `npx vitest run menu/src/order.test.ts`
Expected: PASS

- [ ] **Step 5: Commit**

```bash
git add menu/src/order.ts menu/src/order.test.ts
git commit -m "The menu remembers where to send it"
```

---

### Task 2: The whole basket as one WhatsApp message

**Files:**
- Modify: `menu/src/order.ts`
- Test: `menu/src/order.test.ts`

**Interfaces:**
- Consumes: `Delivery` from Task 1; `basketItems(products)` (already there, line 56) which returns `{ product, size, qty }[]` and already drops sizes that have left the menu.
- Produces:

```ts
export function basketMessage(
  items: { product: MenuProduct; size: MenuSize; qty: number }[],
  who: Delivery,
  opts: { showPrices: boolean; photo?: string | null },
): string
```

The shape it builds, exactly:

```
مرحباً لطافة، أود طلب:

• خمرة — 100 ml × 1 — 45,000 د.ع
• اسد — 100 ml × 2 — 70,000 د.ع

المجموع: 115,000 د.ع

المدينة: دهوك
العنوان: مزي مول، قرب مطعم بياره
الهاتف: 0750 123 4567
```

A line's price is the size's price × its quantity, through `fmt()`. The first line is `menuWord('ar', 'wa_hello')`. `المجموع`, `المدينة`, `العنوان` and `الهاتف` are literals in this module, not i18n keys — the message is Arabic whatever the reader's language. The photo address, when given, goes last after a blank line.

- [ ] **Step 1: Write the failing tests** in `menu/src/order.test.ts`

```ts
describe('the whole basket, written out for WhatsApp', () => {
  const who = { city: 'دهوك', address: 'مزي مول', phone: '0750 123 4567' }
  const line = (en: string, ar: string, label: string, priceIQD: number | null, qty: number) => ({
    product: { name: { en, ar, ku: '' } } as MenuProduct,
    size: { label, priceIQD } as MenuSize,
    qty,
  })

  it('names every perfume with its size, quantity and price, then the total and where it goes', () => {
    const m = basketMessage([line('Khamrah', 'خمرة', '100 ml', 45000, 1), line('Asad', 'اسد', '100 ml', 35000, 2)], who, { showPrices: true })
    expect(m).toContain('• خمرة — 100 ml × 1 — 45,000')
    expect(m).toContain('• اسد — 100 ml × 2 — 70,000')
    expect(m).toContain('المجموع: 115,000')
    expect(m).toContain('المدينة: دهوك')
    expect(m).toContain('العنوان: مزي مول')
    expect(m).toContain('الهاتف: 0750 123 4567')
  })

  it('leaves prices out when the shop has hidden them', () => {
    const m = basketMessage([line('Khamrah', 'خمرة', '100 ml', null, 2)], who, { showPrices: false })
    expect(m).toContain('• خمرة — 100 ml × 2')
    expect(m).not.toContain('المجموع')
    expect(m).not.toMatch(/\d{2},\d{3}/)
    expect(m).toContain('المدينة: دهوك')
  })

  it('uses the Arabic name, and falls back to English when there is none', () => {
    expect(basketMessage([line('Mystery', '', '50 ml', 1000, 1)], who, { showPrices: true })).toContain('• Mystery — 50 ml')
  })

  it('carries the bottle photo only when the order is one perfume', () => {
    const one = [line('Khamrah', 'خمرة', '100 ml', 45000, 1)]
    expect(basketMessage(one, who, { showPrices: true, photo: 'https://x/a.webp' })).toContain('https://x/a.webp')
    const two = [...one, line('Asad', 'اسد', '100 ml', 35000, 1)]
    expect(basketMessage(two, who, { showPrices: true, photo: 'https://x/a.webp' })).not.toContain('https://x/a.webp')
  })

  it('survives a long order and a long address through a wa.me link', () => {
    const many = Array.from({ length: 40 }, (_, i) => line(`P${i}`, `ع${i}`, '100 ml', 45000, 3))
    const m = basketMessage(many, { ...who, address: 'ا'.repeat(400) }, { showPrices: true })
    const url = `https://wa.me/9647501112222?text=${encodeURIComponent(m)}`
    expect(() => new URL(url)).not.toThrow()
    expect(decodeURIComponent(url.split('text=')[1])).toBe(m)
  })
})
```

- [ ] **Step 2: Run them and watch them fail**

Run: `npx vitest run menu/src/order.test.ts`
Expected: FAIL — `basketMessage` is not exported.

- [ ] **Step 3: Implement `basketMessage` in `menu/src/order.ts`**

Put it beside `orderMessage`, which keeps its place for now. Reuse `fmt` and `menuWord`, both already imported.

- [ ] **Step 4: Run them and watch them pass**

Run: `npx vitest run menu/src/order.test.ts`
Expected: PASS

- [ ] **Step 5: Commit**

```bash
git add menu/src/order.ts menu/src/order.test.ts
git commit -m "The whole order says itself in one message"
```

---

### Task 3: The order panel asks for the city, the address and the phone

**Files:**
- Modify: `menu/src/OrderBar.tsx` (`Form`, lines 75–138; `Sent`, lines 63–73; `OrderBar`, lines 32–61)
- Modify: `menu/src/i18n.ts` (all three dictionaries)
- Modify: `menu/src/MenuApp.tsx:132` — `OrderBar` now needs the whole `data`
- Test: `menu/src/orderbar.test.tsx` (create; follow `preview.test.tsx` for the preview-message harness)

**Interfaces:**
- Consumes: `delivery` (Task 1), `basketMessage` (Task 2), `orderNumber(data)` and `menuSettings(data)` from `./api`.
- Produces: `<OrderBar data={data} lang={lang} open={boolean} onOpenChange={(o: boolean) => void} />`. The `products` prop is replaced by `data`; `open` is now controlled from outside so Task 4 can open it.

New i18n keys, in `en`, `ar` and `ku`:

| key | en | ar |
|---|---|---|
| `city` | City | المدينة |
| `city_ph` | Duhok | دهوك |
| `address` | Address | العنوان |
| `address_ph` | Area, street, a landmark | المنطقة، الشارع، أقرب نقطة دالة |
| `need_city` | Please write your city. | يرجى كتابة المدينة. |
| `need_address` | Please write the address we should deliver to. | يرجى كتابة العنوان الذي نوصل إليه. |
| `wa_opened` | Your order is open in WhatsApp — press send there. | طلبك مفتوح في واتساب — اضغط إرسال هناك. |
| `empty_now` | Empty the basket | إفراغ السلة |

Kurdish follows the voice of the keys already there.

Keys to delete from all three dictionaries, because nothing will use them: `shop_name`, `shop_name_ph`, `order_note`, `order_note_ph`, `need_name`, `sent_body`, `order_busy`, `order_gone`, `order_failed`.

- [ ] **Step 1: Write the failing tests** in `menu/src/orderbar.test.tsx`

```tsx
it('asks for the city, the address and the phone, in that order, and opens WhatsApp with them', async () => { /* … */ })
it('refuses to send with a blank city or address, saying which', async () => { /* … */ })
it('takes a phone written in Arabic-Indic digits', async () => { /* … */ })
it('keeps the basket after sending, and empties it only when asked', async () => { /* … */ })
it('cannot send when every size in the basket has left the menu', async () => { /* … */ })
it('fills the three boxes from last time', async () => { /* … */ })
```

Assert the field order by reading the rendered `label` elements in document order and expecting `['المدينة', 'العنوان', 'رقم الهاتف']` in Arabic. Assert the WhatsApp hand-off by stubbing `window.open` with `vi.fn()` and checking its first argument starts with `https://wa.me/` and that the decoded `text=` contains `المدينة: دهوك`. For the Arabic-Indic case, type `٠٧٥٠١٢٣٤٥٦٧` and expect no error and `window.open` called.

- [ ] **Step 2: Run them and watch them fail**

Run: `npx vitest run menu/src/orderbar.test.tsx`
Expected: FAIL — the fields do not exist.

- [ ] **Step 3: Rewrite `Form` in `menu/src/OrderBar.tsx`**

Three fields in order — city, address, phone — seeded from `delivery.read()`. Keep the existing `field` class string and the label/input markup already there (lines 121–126), so it looks unchanged. Validation, in order: city blank → `need_city`; address blank → `need_address`; phone with fewer than 6 digits → `need_phone`. Count digits with a class that includes Arabic-Indic digits (`٠-٩`), not `\D`. On success: `delivery.save(...)`, then `window.open(link, '_blank', 'noopener')` with `link` built from `orderNumber(data)` and `basketMessage(items, who, { showPrices: menuSettings(data).showPrices, photo: items.length === 1 ? photoUrl(items[0].product.image) : null })`, then show the sent state. The send button stays disabled while `items.length === 0`.

- [ ] **Step 4: Rewrite `Sent`** — it no longer takes an order number. It shows `t('sent_title')`, `t('wa_opened')`, a `t('empty_now')` button calling `basket.clear()` then closing, and `t('sent_done')` which closes and leaves the basket alone.

- [ ] **Step 5: Change `OrderBar`'s props** to `{ data, lang, open, onOpenChange }`, take `products` from `data.products`, and drive the panel from `open` instead of its own state. Update `MenuApp.tsx:132` to pass them, holding the new `orderOpen` state next to `open` at line 34.

- [ ] **Step 6: Run them and watch them pass**

Run: `npx vitest run menu/src/orderbar.test.tsx`
Expected: PASS

- [ ] **Step 7: Commit**

```bash
git add menu/src/OrderBar.tsx menu/src/i18n.ts menu/src/MenuApp.tsx menu/src/orderbar.test.tsx
git commit -m "The order asks where it is going before it leaves"
```

---

### Task 4: One way to order — the perfume's button joins the basket

**Files:**
- Modify: `menu/src/ProductSheet.tsx:36` (the `link`), `:115–120` (the WhatsApp anchor)
- Modify: `menu/src/MenuApp.tsx:131` — pass the new handler to `ProductSheet`
- Modify: `menu/src/order.ts` — delete `placeOrder` and `OrderSender`
- Test: `menu/src/orderbar.test.tsx`

**Interfaces:**
- Consumes: `onOrder` from `MenuApp`, `basket.add` from `./order`.
- Produces: `<ProductSheet product data onClose onOrder={() => void} />`.

- [ ] **Step 1: Write the failing test** in `menu/src/orderbar.test.tsx`

```tsx
it('puts the perfume in the basket and opens the order panel, instead of leaving for WhatsApp', async () => {
  // open Khamrah, press اطلب عبر واتساب
  // expect: no <a href="https://wa.me/…"> was followed, the basket holds that size,
  // and the panel showing المدينة is on screen
})
```

- [ ] **Step 2: Run it and watch it fail**

Run: `npx vitest run menu/src/orderbar.test.tsx`
Expected: FAIL — the sheet still renders an anchor to `wa.me`.

- [ ] **Step 3: Change the sheet's WhatsApp control**

Replace the `<a href={link}>` (lines 116–119) with a `<button type="button">` of the same classes and icon that calls `basket.add(size.id)` then `onOrder()`. Delete the now-unused `link`, `ask` and `wa` plumbing at lines 33–36 and the `orderMessage`/`photoUrl` imports if nothing else in the file uses them. Keep the button hidden when the shop has no WhatsApp number, as `wa && !soldOut(p)` does today.

- [ ] **Step 4: Retire the server order path** — delete `placeOrder` and `OrderSender` from `menu/src/order.ts`, and `orderMessage` if Task 3 left it with no callers. Confirm with `grep -rn "api/v1/orders\|placeOrder" menu/src` that the menu no longer reaches the server to place an order.

- [ ] **Step 5: Run the whole suite and the type check**

Run: `npm run typecheck && npm test`
Expected: PASS, with no unused-export or unused-import errors.

- [ ] **Step 6: Commit**

```bash
git add menu/src/ProductSheet.tsx menu/src/MenuApp.tsx menu/src/order.ts menu/src/orderbar.test.tsx
git commit -m "One road out of the menu, and it knows the address"
```

---

### Task 5: Seen working, then shipped

**Files:** none changed unless something is found.

- [ ] **Step 1:** `npm run build:backend`, then `preview_start` the `lattafa-e-web` server and feed it real menu data through the preview channel, as the earlier session did.
- [ ] **Step 2:** In Arabic: add two perfumes, press the order button, fill المدينة / العنوان / رقم الهاتف, and read the `wa.me` link the page would open — check every line of the message against the shape in Task 2.
- [ ] **Step 3:** Reload and confirm the three boxes come back filled, and the basket is still there.
- [ ] **Step 4:** In English, confirm the panel reads English while the message stays Arabic.
- [ ] **Step 5:** Commit the rebuilt `backend/public/`, push, and run `/root/lattafa-deploy.sh`, recording every site's HTTPS status before and after.
