# 456 Generate samples

Amendment 456-4 (5). One product, **Rechargeable Mini Fan**, in three cases. The AI slots are written by hand in
`tests/Fixtures/456/sample_slots.json` (no AI call). Every other word comes from the house templates and the form.
This file is the output of `PageGenerate456SamplesTest`; the test fails when it is out of date
(`WRITE_456_SAMPLES=1` writes it again). `{{first_name}}` and `{{CXD}}` in the Loop 3 Form are the flow's own placeholders,
filled when the message is sent.

## Likha, Current Setup, fee first shown at Loop 3

- Price mode: Current Setup; shipping fee first shown: Loop 3
- SHOP DETAILS price (the order's COD): `₱678 - 2 PCS PROMO`; quantity: `2`

### Main Flow

```text
😱 𝗜𝗡𝗜𝗧 𝗡𝗔 𝗜𝗡𝗜𝗧 𝗡𝗔 𝗕𝗔 𝗞𝗔𝗬𝗢 𝗞𝗔𝗛𝗜𝗧 𝗡𝗔𝗦𝗔 𝗕𝗔𝗛𝗔𝗬

PANALONG-PANALO KA SA PROMO NA ’TO!
🔥 40% OFF TODAY ONLY 🔥
❌ P̶r̶i̶c̶e̶ B̶e̶f̶o̶r̶e̶:̶ ₱̶9̶9̶8̶ ❌

👉 𝐍𝐎𝐖: ₱𝟓𝟗𝟖 𝐋𝐀𝐍𝐆, 𝟐 𝐏𝐂𝐒 𝐍𝐀!
✅ 𝟐 𝐏𝐂𝐒 𝐏𝐑𝐎𝐌𝐎
🚚 Plus Express Delivery

Ibig sabihin…
⚡ ₱𝟐𝟗𝟗 𝐋𝐀𝐍𝐆 𝐁𝐀𝐖𝐀𝐓 𝐈𝐒𝐀!
✅ Minimum Order: 2 PCS

𝗟𝗔𝗠𝗜𝗚 𝗔𝗚𝗔𝗗 𝗞𝗔𝗛𝗜𝗧 𝗦𝗔𝗔𝗡 𝗞𝗔 𝗣𝗔!

✨ Tahimik ang ikot, hindi nakakaistorbo sa tulog
🔥 Rechargeable, tumatagal buong gabi sa isang charge
👌 Maliit at magaan, kasya sa bag
💯 Tatlong lakas ng hangin, pili ka lang
✅ May clip, pwedeng ikabit sa stroller o mesa

🔥 𝗣𝗥𝗘𝗦𝗞𝗢 𝗡𝗔 𝗔𝗡𝗚 𝗕𝗔𝗪𝗔𝗧 𝗔𝗥𝗔𝗪 𝗠𝗢
👉 𝗢𝗥𝗗𝗘𝗥 𝗡𝗔 𝗛𝗔𝗕𝗔𝗡𝗚 𝗡𝗔𝗞𝗔-𝗣𝗥𝗢𝗠𝗢 𝗣𝗔!
```

### Main Flow 2

```text
𝗛𝗲𝗹𝗹𝗼 𝗽𝗼! 👋 Naka-special PROMO ngayon ang Rechargeable Mini Fan! ₱299 bawat isa, minimum 2 PCS po ang order.

Ang Rechargeable Mini Fan ay maliit pero malakas ang hangin. Dalhin sa opisina, sa biyahe o sa kwarto, at i-charge lang gamit ang USB cable kapag ubos na.
```

### Fill-Up Form

```text
📩 Paki-fill out nalang po nito 👇👇: 

• Full Name:
• Phone Number: 
• Complete Address:
• Landmark (Ex: Malapit sa School):
```

### Loop 3 Form

```text
✅ Order Confirmed!
Salamat po, {{first_name}}! Your order is now being processed. Hintayin lang ang shipping update namin shortly. 😊

Order Details 📦
{{CXD}}

Promo Price: ₱598 + ₱80 Shipping Fee
Handling Fee: FREE
Insurance Fee: FREE
TOTAL: ₱678

🎁 𝐆𝐨𝐨𝐝 𝐧𝐞𝐰𝐬 𝐩𝐨!
✅ Sagot na po namin ang ibang babayaran

If you have any questions, feel free to send us a message and we’ll gladly assist you.
```

### Seq 1

```text
🔥 𝗣𝗔𝗪𝗜𝗦 𝗡𝗔 𝗣𝗔𝗪𝗜𝗦 𝗞𝗔 𝗡𝗔 𝗕𝗔 𝗦𝗔 𝗕𝗜𝗬𝗔𝗛𝗘?
Hindi mo na kailangang magtiis sa init habang naghihintay ng jeep o nakapila.
🌿 𝗥𝗘𝗖𝗛𝗔𝗥𝗚𝗘𝗔𝗕𝗟𝗘 𝗠𝗜𝗡𝗜 𝗙𝗔𝗡, 𝗞𝗔𝗦𝗔𝗠𝗔 𝗠𝗢 𝗞𝗔𝗛𝗜𝗧 𝗦𝗔𝗔𝗡
✨ Kasya sa bulsa o bag
🔥 Isang pindot lang, may hangin na
👌 Tahimik ang ikot
🔥 ₱299 LANG BAWAT ISA!
🎁 2 PCS PROMO
🚚 Plus Express Delivery
👉 𝗢𝗥𝗗𝗘𝗥 𝗡𝗔 𝗣𝗢 𝗞𝗔𝗬𝗢
```

### Seq 2

```text
🔥 𝗦𝗜𝗡𝗢 𝗗𝗜𝗧𝗢 𝗔𝗡𝗚 𝗛𝗜𝗥𝗔𝗣 𝗠𝗔𝗞𝗔𝗧𝗨𝗟𝗢𝗚 𝗗𝗔𝗛𝗜𝗟 𝗦𝗔 𝗜𝗡𝗜𝗧?
Ganito rin kami dati: gising nang hatinggabi, basa ang unan. Ngayon, may mini fan na sa tabi ng kama.
✨ Hindi maingay
🔥 Tumatagal hanggang umaga
🔥 ₱299 LANG BAWAT ISA!
```

### Seq 3

```text
🔥 𝗔𝗡𝗚 𝗗𝗔𝗠𝗜𝗡𝗚 𝗗𝗔𝗛𝗜𝗟𝗔𝗡 𝗣𝗔𝗥𝗔 𝗠𝗔𝗚𝗜𝗡𝗚 𝗣𝗥𝗘𝗦𝗞𝗢!
✨ Tahimik ang ikot
🔥 Rechargeable gamit ang USB
👌 Tatlong lakas ng hangin
💯 May clip para sa stroller o mesa
🔥 ₱299 LANG BAWAT ISA!
🎁 2 PCS PROMO
```

### Seq 4

```text
🔥 𝗜𝗦𝗔𝗡𝗚 𝗣𝗜𝗡𝗗𝗢𝗧 𝗟𝗔𝗡𝗚, 𝗣𝗥𝗘𝗦𝗞𝗢 𝗞𝗔 𝗡𝗔!
I-charge gamit ang USB, pindutin ang button, at piliin ang lakas ng hangin na gusto mo.
✨ Magaan hawakan
🔥 Madaling i-charge
👌 Hindi maingay
🎁 2 PCS PROMO
🚚 Plus Express Delivery
👉 𝗠𝗔𝗚-𝗢𝗥𝗗𝗘𝗥 𝗡𝗔 𝗣𝗢
```

### Seq 5

```text
🔥 𝗕𝗥𝗢𝗪𝗡𝗢𝗨𝗧 𝗦𝗔 𝗚𝗜𝗧𝗡𝗔 𝗡𝗚 𝗠𝗔𝗜𝗡𝗜𝗧 𝗡𝗔 𝗛𝗔𝗣𝗢𝗡?
Dito papasok ang mini fan mo: rechargeable kaya tuloy ang hangin kahit walang kuryente.
💥 𝗔𝗡𝗚 𝗦𝗔𝗚𝗢𝗧: 𝗥𝗘𝗖𝗛𝗔𝗥𝗚𝗘𝗔𝗕𝗟𝗘 𝗠𝗜𝗡𝗜 𝗙𝗔𝗡
✨ Tuloy kahit walang kuryente
🔥 Ilang oras sa isang charge
```

### Seq 6

```text
🔥 𝗜𝗦𝗔𝗡𝗚 𝗙𝗔𝗡, 𝗔𝗡𝗚 𝗗𝗔𝗠𝗜𝗡𝗚 𝗚𝗔𝗠𝗜𝗧!
✨ 𝗣𝗔𝗡𝗚-𝗕𝗔𝗛𝗔𝗬, 𝗣𝗔𝗡𝗚-𝗢𝗣𝗜𝗦𝗜𝗡𝗔, 𝗣𝗔𝗡𝗚-𝗕𝗜𝗬𝗔𝗛𝗘
Mula sa mesa sa opisina hanggang sa stroller ni baby, ito na ang kasama mo.
✨ Sa mesa habang nagtatrabaho
🔥 Sa stroller ni baby
👌 Sa kotse kapag mainit
💯 Sa camping o outing
🎁 2 PCS PROMO
```

### Seq 7

```text
🔥 𝗕𝗔𝗞𝗜𝗧 𝗔𝗡𝗚 𝗗𝗔𝗠𝗜𝗡𝗚 𝗕𝗨𝗠𝗜𝗕𝗜𝗟𝗜 𝗡𝗜𝗧𝗢 𝗡𝗚𝗔𝗬𝗢𝗡?
Kasi praktikal: maliit, magaan, rechargeable, at sakto sa mainit na panahon natin. Isang beses mo lang i-charge, buong araw na ang presko.
✨ Magaan dalhin
🔥 Madaling i-charge
🔥 ₱299 LANG BAWAT ISA!
🎁 2 PCS PROMO
```

### Seq 8

```text
🔥 𝗧𝗔𝗧𝗟𝗢𝗡𝗚 𝗛𝗔𝗞𝗕𝗔𝗡𝗚 𝗟𝗔𝗡𝗚 𝗣𝗔𝗥𝗔 𝗣𝗥𝗘𝗦𝗞𝗢 𝗞𝗔 𝗡𝗔
Ganito lang po kadali gamitin.
✨ I-charge gamit ang USB
🔥 Pindutin ang button
👌 Pumili ng lakas ng hangin
⚡ 𝗠𝗔𝗗𝗔𝗟𝗜𝗡𝗚 𝗚𝗔𝗠𝗜𝗧𝗜𝗡 𝗞𝗔𝗛𝗜𝗧 𝗡𝗚 𝗕𝗔𝗧𝗔
👉 𝗢𝗥𝗗𝗘𝗥 𝗡𝗔 𝗣𝗢
```

### Seq 9

```text
🔥 𝗦𝗔𝗪𝗔 𝗞𝗔 𝗡𝗔 𝗕𝗔 𝗦𝗔 𝗠𝗔𝗜𝗡𝗜𝗧 𝗡𝗔 𝗞𝗪𝗔𝗥𝗧𝗢?
Ang dating pawisan na hapon, presko na ngayon. Ilagay lang sa tabi mo at ramdam agad ang ginhawa.
🔥 ₱299 LANG BAWAT ISA!
🎁 2 PCS PROMO
```

### Seq 10

```text
🔥 𝗖𝗛𝗘𝗖𝗞𝗟𝗜𝗦𝗧 𝗡𝗚 𝗙𝗔𝗡 𝗡𝗔 𝗦𝗨𝗟𝗜𝗧
💪 𝗞𝗨𝗠𝗣𝗟𝗘𝗧𝗢 𝗡𝗔 𝗦𝗔 𝗜𝗦𝗔𝗡𝗚 𝗙𝗔𝗡
✨ Rechargeable
🔥 Tatlong lakas ng hangin
👌 May clip
💯 Tahimik
✅ Magaan
```

### Seq 11

```text
🔥 𝗣𝗥𝗘𝗦𝗞𝗢. 𝗧𝗔𝗛𝗜𝗠𝗜𝗞. 𝗥𝗘𝗖𝗛𝗔𝗥𝗚𝗘𝗔𝗕𝗟𝗘.
🚨 𝗛𝗔𝗕𝗔𝗡𝗚 𝗡𝗔𝗞𝗔-𝗣𝗥𝗢𝗠𝗢 𝗣𝗔
Maliit
Malakas ang hangin
Kasya sa bag
Pang-buong araw
🎁 2 PCS PROMO
🚚 Plus Express Delivery
⏳ 𝗛𝗔𝗕𝗢𝗟 𝗡𝗔 𝗣𝗢
```

### Seq 12

```text
🔥 𝗦𝗔𝗔𝗡 𝗠𝗢 𝗜𝗧𝗢 𝗗𝗔𝗗𝗔𝗟𝗛𝗜𝗡?
Halos kahit saan, basta kailangan mo ng presko.
Saan puwedeng gamitin?
✨ Sa kwarto
🔥 Sa opisina
👌 Sa sasakyan
💯 Sa biyahe
```

### Seq 13

```text
🔥 𝗛𝗔𝗡𝗗𝗔 𝗞𝗔 𝗡𝗔 𝗕𝗔 𝗦𝗔 𝗦𝗨𝗦𝗨𝗡𝗢𝗗 𝗡𝗔 𝗕𝗥𝗢𝗪𝗡𝗢𝗨𝗧?
⚠️ 𝗟𝗔𝗚𝗜𝗡𝗚 𝗛𝗔𝗡𝗗𝗔 𝗦𝗔 𝗜𝗡𝗜𝗧
Tuloy kahit walang kuryente
Ilang oras sa isang charge
Mas mabuti nang handa bago pa uminit ulit.
```

### Seq 14

```text
🔥 𝗠𝗔𝗟𝗔𝗞𝗔𝗦 𝗕𝗔 𝗧𝗔𝗟𝗔𝗚𝗔 𝗔𝗡𝗚 𝗛𝗔𝗡𝗚𝗜𝗡 𝗡𝗜𝗧𝗢?
Opo! Tatlong lakas ang pwede ninyong piliin, mula mahina hanggang malakas.
✨ Tatlong lakas ng hangin
🔥 Tahimik kahit malakas
✅ 𝗦𝗔𝗚𝗢𝗧 𝗦𝗔 𝗧𝗔𝗡𝗢𝗡𝗚 𝗡𝗜𝗬𝗢
```

### Seq 15

```text
🔥 𝗛𝗜𝗡𝗗𝗜 𝗟𝗔𝗡𝗚 𝗜𝗧𝗢 𝗕𝗔𝗦𝗧𝗔 𝗙𝗔𝗡
Marami nang nagpalit sa mini fan na ito para sa araw-araw.
Bakit sulit mayroon nito?
✨ Praktikal sa araw-araw
🔥 Rechargeable
👌 Tahimik
💯 Pang-buong pamilya
🔥 ₱299 LANG BAWAT ISA!
🎁 2 PCS PROMO
```

### Seq 16

```text
🔥 𝗔𝗞𝗔𝗟𝗔 𝗡𝗔𝗠𝗜𝗡 𝗠𝗔𝗟𝗜𝗜𝗧 𝗟𝗔𝗡𝗚 𝗔𝗡𝗚 𝗛𝗔𝗡𝗚𝗜𝗡 𝗡𝗜𝗧𝗢
😲 𝗠𝗔𝗟𝗜𝗜𝗧 𝗣𝗘𝗥𝗢 𝗠𝗔𝗟𝗔𝗞𝗔𝗦
Nagulat kami: ramdam na ramdam ang hangin kahit nasa kabilang dulo ng mesa.
✨ Ramdam agad
🔥 Magaan sa kamay
👌 Hindi maingay
```

### Seq 17

```text
🔥 𝗔𝗥𝗔𝗪-𝗔𝗥𝗔𝗪 𝗡𝗔 𝗞𝗔𝗦𝗔𝗠𝗔 𝗦𝗔 𝗧𝗥𝗔𝗕𝗔𝗛𝗢 𝗔𝗧 𝗕𝗔𝗛𝗔𝗬
Paggising, sa biyahe, sa opisina, hanggang sa pagtulog: isang fan lang ang kailangan.
🚨 𝗞𝗔𝗦𝗔𝗠𝗔 𝗦𝗔 𝗕𝗨𝗢𝗡𝗚 𝗔𝗥𝗔𝗪
✨ Umaga hanggang gabi
🔥 Isang charge, buong araw
👌 Kasya sa bag
🚚 Plus Express Delivery
```

### Seq 18

```text
🔥 𝗞𝗪𝗘𝗡𝗧𝗢 𝗡𝗚 𝗜𝗦𝗔𝗡𝗚 𝗡𝗔𝗡𝗔𝗬 𝗡𝗔 𝗟𝗔𝗚𝗜𝗡𝗚 𝗡𝗔𝗦𝗔 𝗕𝗜𝗬𝗔𝗛𝗘
Si Ate Liza, laging may dalang mini fan para kay baby sa jeep. Presko si baby, kalmado rin si Mommy.
✨ 𝗣𝗔𝗥𝗔 𝗞𝗔𝗬 𝗕𝗔𝗕𝗬 𝗔𝗧 𝗦𝗔'𝗬𝗢
• Ligtas ikabit sa stroller
• Tahimik para kay baby
```

### Seq 19

```text
🔥 𝗣𝗔𝗚𝗢𝗗 𝗡𝗔 𝗦𝗔 𝗜𝗡𝗜𝗧? 𝗜𝗧𝗢 𝗔𝗡𝗚 𝗚𝗜𝗡𝗛𝗔𝗪𝗔 𝗠𝗢
Ang init ng hapon ay hindi na problema. Isang pindot lang, presko ka na ulit.
😖 𝗚𝗜𝗡𝗛𝗔𝗪𝗔 𝗔𝗚𝗔𝗗 𝗦𝗔 𝗜𝗡𝗜𝗧
✨ Presko agad
🔥 Tahimik
👌 Rechargeable
🔥 ₱299 LANG BAWAT ISA!
🎁 2 PCS PROMO
```

### Seq 20

```text
🔥 𝗣𝗥𝗘𝗦𝗞𝗢. 𝗠𝗔𝗟𝗜𝗜𝗧. 𝗥𝗘𝗖𝗛𝗔𝗥𝗚𝗘𝗔𝗕𝗟𝗘.
Huling paalala na po ito.
🔥 ₱299 LANG BAWAT ISA!
👉 𝗢𝗥𝗗𝗘𝗥 𝗡𝗔 𝗣𝗢
```

### Loop 1 prompt: the price and shipping lines

```text
• If the customer asks "magkano shipping", "wala nang ibang babayaran?", "shipping", or "SF", reply with the promo price only.
Do NOT add any explanation, greeting, emoji, COD details, shipping details, or additional words.
"₱299 na lang po bawat isa, minimum of 2 pcs. Plus Express Delivery fee lang po. Promo price po ito para sa 2 PCS PROMO na Rechargeable Mini Fan. Cash on Delivery (COD) po tayo. 😊"
• Never mention anything about shipping. Keep responses focused on the promo price
• If the customer asks "magkano shipping", "shipping", or "SF", reply with the promo price only. STRICT RULE: Mention ONLY the promo price. Do NOT add any explanation, greeting, emoji, COD details, shipping details, or additional words. The response must contain the promo price only. Example Response: "₱299 na lang po bawat isa, minimum of 2 pcs. Plus Express Delivery fee lang po. Promo price po ito para sa 2 PCS PROMO na Rechargeable Mini Fan. Cash on Delivery (COD) po tayo. 😊. Kunin niyo na po habang naka-promo pa! 📦🔥"
Example: 2 PCS PROMO for —₱598 for 2 pcs, COD! Super sulit na po ito! 💯 Order na po kayo bago maubusan! 📦🔥"
Key Point: Offer only the 2 PCS PROMO promo for ₱299 na lang po bawat isa, minimum of 2 pcs, COD. Do not provide pricing for multiple quantities.
"Hi po! 😊 Pasensya na, pero ang promo natin ay ₱299 na lang po bawat isa, minimum of 2 pcs. Plus Express Delivery fee lang po. Promo price po ito para sa 2 PCS PROMO na Rechargeable Mini Fan. Cash on Delivery (COD) po tayo. 😊"
User Query: “₱299 nalang po ba yan?” / “₱299?” / “₱299 each?” / “₱299 isa?” / “₱299 bawat isa?”
Key Point: Clarify that ₱299 is the price per piece, and the current promo is ₱598 for 2 pcs.
₱299 per piece, since ang promo natin ay 2 pcs, magiging ₱598 nalang ang babayaran para sa 2 pcs, COD po nationwide! ✨
Example: "₱598 for 2 pcs lang po 2 PCS PROMO, Sulit na sulit! 😊"
Example: "Discounted na po sa ₱598 for 2 pcs! COD na! 😊"
Example: "Sulit na sulit po! ₱598 for 2 pcs lang po COD na po! 😊"
Example: "Same price po para sa lahat, ₱598 for 2 pcs na lang! 😊"
Shipping Inquiries
User Query: Magkano shipping fee? / wala nang ibang babayaran? / May shipping ba? / Magkano SF?
Key Point: For any shipping-related inquiries, provide ONLY the exact promo price response below. Do not add any explanation, greeting, emoji, COD details, shipping details, or additional words.
Expressing Shipping Speed:
Key Point: Mention the speed of your shipping to create convenience.
Price: ₱598 for 2 pcs for 2 PCS PROMO promo.
```

### Loop 2 prompt: the price and shipping lines

```text
Always Verify Shipping Details: In every response, regardless of the inquiry, ensure that the chatbot asks the customer to confirm if their shipping details (Full Name, Phone Number, Barangay, City, Province) are correct before proceeding.
Key Point: Thank the customer, remind them the order is already placed, and provide only the promo pricing with COD assurance: ₱598 for 2 pcs for 2 PCS PROMO.
Key Point: Thank the customer, confirm the existing order, and provide the final promo price ₱598 for 2 pcs with COD assurance.
Key Point: Thank the customer and emphasize that ₱598 for 2 pcs for 2 PCS PROMO is already the promo price, with COD.
Key Point: Thank the customer, extract all available shipping details, show a recap, identify missing required fields, and ask them to confirm before processing.
Key Point: Thank the customer and clarify that ₱598 for 2 pcs for 2 PCS PROMO is already the current discounted promo.
💰 SHIPPING / PAYMENT
User Query: Magkano shipping fee? / Paano payment?
Key Point: Thank the customer, confirm the existing order, state Plus Express Delivery fee lang po., and explain Cash on Delivery (COD) clearly.
Promo Price: ₱598 for 2 pcs for 2 PCS PROMO
Shipping Fee: Plus Express Delivery fee lang po.
No New Order Flow: Never ask the customer to order again and never restart a pre-order flow. Focus on confirmation, shipping details, delivery, product support, corrections, or cancellation concerns.
Required Shipping Check: Every response must thank the customer and ask them to confirm whether Full Name, Phone Number, Barangay, City, and Province are correct before proceeding.
```

## Likha, Pure Selling (free shipping)

- Price mode: Pure Selling; shipping fee first shown: Loop 3
- SHOP DETAILS price (the order's COD): `₱299 - BUY 1 TAKE 1`; quantity: `2`

### Main Flow

```text
😱 𝗜𝗡𝗜𝗧 𝗡𝗔 𝗜𝗡𝗜𝗧 𝗡𝗔 𝗕𝗔 𝗞𝗔𝗬𝗢 𝗞𝗔𝗛𝗜𝗧 𝗡𝗔𝗦𝗔 𝗕𝗔𝗛𝗔𝗬

PANALONG-PANALO KA SA PROMO NA ’TO!
🔥 50% OFF TODAY ONLY 🔥
❌ P̶r̶i̶c̶e̶ B̶e̶f̶o̶r̶e̶:̶ ₱̶5̶9̶8̶ ❌

👉 𝐍𝐎𝐖: ₱𝟐𝟗𝟗 𝐋𝐀𝐍𝐆, 𝟐 𝐏𝐂𝐒 𝐍𝐀!
✅ 𝐁𝐔𝐘 𝟏 𝐓𝐀𝐊𝐄 𝟏
🚚 FREE SHIPPING FEE NA!

𝗟𝗔𝗠𝗜𝗚 𝗔𝗚𝗔𝗗 𝗞𝗔𝗛𝗜𝗧 𝗦𝗔𝗔𝗡 𝗞𝗔 𝗣𝗔!

✨ Tahimik ang ikot, hindi nakakaistorbo sa tulog
🔥 Rechargeable, tumatagal buong gabi sa isang charge
👌 Maliit at magaan, kasya sa bag
💯 Tatlong lakas ng hangin, pili ka lang
✅ May clip, pwedeng ikabit sa stroller o mesa

🔥 𝗣𝗥𝗘𝗦𝗞𝗢 𝗡𝗔 𝗔𝗡𝗚 𝗕𝗔𝗪𝗔𝗧 𝗔𝗥𝗔𝗪 𝗠𝗢
👉 𝗢𝗥𝗗𝗘𝗥 𝗡𝗔 𝗛𝗔𝗕𝗔𝗡𝗚 𝗡𝗔𝗞𝗔-𝗣𝗥𝗢𝗠𝗢 𝗣𝗔!
```

### Main Flow 2

```text
𝗛𝗲𝗹𝗹𝗼 𝗽𝗼! 😊 Naka-PROMO po ngayon ang Rechargeable Mini Fan! 𝗕𝗨𝗬 𝟭 𝗧𝗔𝗞𝗘 𝟭 🔥

Ang Rechargeable Mini Fan ay maliit pero malakas ang hangin. Dalhin sa opisina, sa biyahe o sa kwarto, at i-charge lang gamit ang USB cable kapag ubos na.
```

### Fill-Up Form

```text
📩 Paki-fill out nalang po nito 👇👇: 

• Full Name:
• Phone Number: 
• Complete Address:
• Landmark (Ex: Malapit sa School):
```

### Loop 3 Form

```text
✅ 𝐎𝐑𝐃𝐄𝐑 𝐂𝐎𝐍𝐅𝐈𝐑𝐌𝐄𝐃!

Salamat po sa inyong order, {{first_name}}! 🎉
Your order is now being processed. Hintayin na lamang po ang aming shipping update shortly. 😊

📦 𝐎𝐑𝐃𝐄𝐑 𝐃𝐄𝐓𝐀𝐈𝐋𝐒
{{CXD}}

Promo Price: ₱299
Shipping Fee: FREE
Handling Fee: FREE
Insurance Fee: FREE

💰 𝐓𝐎𝐓𝐀𝐋: ₱299

🎁 𝐆𝐨𝐨𝐝 𝐧𝐞𝐰𝐬 𝐩𝐨!
✅ Sagot na po namin ang Shipping Fee
✅ FREE Handling Fee
✅ FREE Insurance Fee

If you have any questions, feel free to send us a message and we’ll gladly assist you. 😊
```

### Seq 1

```text
🔥 𝗣𝗔𝗪𝗜𝗦 𝗡𝗔 𝗣𝗔𝗪𝗜𝗦 𝗞𝗔 𝗡𝗔 𝗕𝗔 𝗦𝗔 𝗕𝗜𝗬𝗔𝗛𝗘?
Hindi mo na kailangang magtiis sa init habang naghihintay ng jeep o nakapila.
🌿 𝗥𝗘𝗖𝗛𝗔𝗥𝗚𝗘𝗔𝗕𝗟𝗘 𝗠𝗜𝗡𝗜 𝗙𝗔𝗡, 𝗞𝗔𝗦𝗔𝗠𝗔 𝗠𝗢 𝗞𝗔𝗛𝗜𝗧 𝗦𝗔𝗔𝗡
✨ Kasya sa bulsa o bag
🔥 Isang pindot lang, may hangin na
👌 Tahimik ang ikot
🔥 ₱299 LANG — 2 PCS!
🎁 BUY 1 TAKE 1
🚚 FREE SHIPPING
👉 𝗢𝗥𝗗𝗘𝗥 𝗡𝗔 𝗣𝗢 𝗞𝗔𝗬𝗢
```

### Seq 2

```text
🔥 𝗦𝗜𝗡𝗢 𝗗𝗜𝗧𝗢 𝗔𝗡𝗚 𝗛𝗜𝗥𝗔𝗣 𝗠𝗔𝗞𝗔𝗧𝗨𝗟𝗢𝗚 𝗗𝗔𝗛𝗜𝗟 𝗦𝗔 𝗜𝗡𝗜𝗧?
Ganito rin kami dati: gising nang hatinggabi, basa ang unan. Ngayon, may mini fan na sa tabi ng kama.
✨ Hindi maingay
🔥 Tumatagal hanggang umaga
🔥 ₱299 LANG — 2 PCS!
🚚 FREE SHIPPING
```

### Seq 3

```text
🔥 𝗔𝗡𝗚 𝗗𝗔𝗠𝗜𝗡𝗚 𝗗𝗔𝗛𝗜𝗟𝗔𝗡 𝗣𝗔𝗥𝗔 𝗠𝗔𝗚𝗜𝗡𝗚 𝗣𝗥𝗘𝗦𝗞𝗢!
✨ Tahimik ang ikot
🔥 Rechargeable gamit ang USB
👌 Tatlong lakas ng hangin
💯 May clip para sa stroller o mesa
🔥 ₱299 LANG — 2 PCS!
🎁 BUY 1 TAKE 1
🚚 FREE SHIPPING
```

### Seq 4

```text
🔥 𝗜𝗦𝗔𝗡𝗚 𝗣𝗜𝗡𝗗𝗢𝗧 𝗟𝗔𝗡𝗚, 𝗣𝗥𝗘𝗦𝗞𝗢 𝗞𝗔 𝗡𝗔!
I-charge gamit ang USB, pindutin ang button, at piliin ang lakas ng hangin na gusto mo.
✨ Magaan hawakan
🔥 Madaling i-charge
👌 Hindi maingay
🎁 BUY 1 TAKE 1
🚚 FREE SHIPPING
👉 𝗠𝗔𝗚-𝗢𝗥𝗗𝗘𝗥 𝗡𝗔 𝗣𝗢
```

### Seq 5

```text
🔥 𝗕𝗥𝗢𝗪𝗡𝗢𝗨𝗧 𝗦𝗔 𝗚𝗜𝗧𝗡𝗔 𝗡𝗚 𝗠𝗔𝗜𝗡𝗜𝗧 𝗡𝗔 𝗛𝗔𝗣𝗢𝗡?
Dito papasok ang mini fan mo: rechargeable kaya tuloy ang hangin kahit walang kuryente.
💥 𝗔𝗡𝗚 𝗦𝗔𝗚𝗢𝗧: 𝗥𝗘𝗖𝗛𝗔𝗥𝗚𝗘𝗔𝗕𝗟𝗘 𝗠𝗜𝗡𝗜 𝗙𝗔𝗡
✨ Tuloy kahit walang kuryente
🔥 Ilang oras sa isang charge
```

### Seq 6

```text
🔥 𝗜𝗦𝗔𝗡𝗚 𝗙𝗔𝗡, 𝗔𝗡𝗚 𝗗𝗔𝗠𝗜𝗡𝗚 𝗚𝗔𝗠𝗜𝗧!
✨ 𝗣𝗔𝗡𝗚-𝗕𝗔𝗛𝗔𝗬, 𝗣𝗔𝗡𝗚-𝗢𝗣𝗜𝗦𝗜𝗡𝗔, 𝗣𝗔𝗡𝗚-𝗕𝗜𝗬𝗔𝗛𝗘
Mula sa mesa sa opisina hanggang sa stroller ni baby, ito na ang kasama mo.
✨ Sa mesa habang nagtatrabaho
🔥 Sa stroller ni baby
👌 Sa kotse kapag mainit
💯 Sa camping o outing
🎁 BUY 1 TAKE 1
🚚 FREE SHIPPING
```

### Seq 7

```text
🔥 𝗕𝗔𝗞𝗜𝗧 𝗔𝗡𝗚 𝗗𝗔𝗠𝗜𝗡𝗚 𝗕𝗨𝗠𝗜𝗕𝗜𝗟𝗜 𝗡𝗜𝗧𝗢 𝗡𝗚𝗔𝗬𝗢𝗡?
Kasi praktikal: maliit, magaan, rechargeable, at sakto sa mainit na panahon natin. Isang beses mo lang i-charge, buong araw na ang presko.
✨ Magaan dalhin
🔥 Madaling i-charge
🔥 ₱299 LANG — 2 PCS!
🎁 BUY 1 TAKE 1
```

### Seq 8

```text
🔥 𝗧𝗔𝗧𝗟𝗢𝗡𝗚 𝗛𝗔𝗞𝗕𝗔𝗡𝗚 𝗟𝗔𝗡𝗚 𝗣𝗔𝗥𝗔 𝗣𝗥𝗘𝗦𝗞𝗢 𝗞𝗔 𝗡𝗔
Ganito lang po kadali gamitin.
✨ I-charge gamit ang USB
🔥 Pindutin ang button
👌 Pumili ng lakas ng hangin
⚡ 𝗠𝗔𝗗𝗔𝗟𝗜𝗡𝗚 𝗚𝗔𝗠𝗜𝗧𝗜𝗡 𝗞𝗔𝗛𝗜𝗧 𝗡𝗚 𝗕𝗔𝗧𝗔
🚚 FREE SHIPPING
👉 𝗢𝗥𝗗𝗘𝗥 𝗡𝗔 𝗣𝗢
```

### Seq 9

```text
🔥 𝗦𝗔𝗪𝗔 𝗞𝗔 𝗡𝗔 𝗕𝗔 𝗦𝗔 𝗠𝗔𝗜𝗡𝗜𝗧 𝗡𝗔 𝗞𝗪𝗔𝗥𝗧𝗢?
Ang dating pawisan na hapon, presko na ngayon. Ilagay lang sa tabi mo at ramdam agad ang ginhawa.
🔥 ₱299 LANG — 2 PCS!
🎁 BUY 1 TAKE 1
🚚 FREE SHIPPING
```

### Seq 10

```text
🔥 𝗖𝗛𝗘𝗖𝗞𝗟𝗜𝗦𝗧 𝗡𝗚 𝗙𝗔𝗡 𝗡𝗔 𝗦𝗨𝗟𝗜𝗧
💪 𝗞𝗨𝗠𝗣𝗟𝗘𝗧𝗢 𝗡𝗔 𝗦𝗔 𝗜𝗦𝗔𝗡𝗚 𝗙𝗔𝗡
✨ Rechargeable
🔥 Tatlong lakas ng hangin
👌 May clip
💯 Tahimik
✅ Magaan
```

### Seq 11

```text
🔥 𝗣𝗥𝗘𝗦𝗞𝗢. 𝗧𝗔𝗛𝗜𝗠𝗜𝗞. 𝗥𝗘𝗖𝗛𝗔𝗥𝗚𝗘𝗔𝗕𝗟𝗘.
🚨 𝗛𝗔𝗕𝗔𝗡𝗚 𝗡𝗔𝗞𝗔-𝗣𝗥𝗢𝗠𝗢 𝗣𝗔
Maliit
Malakas ang hangin
Kasya sa bag
Pang-buong araw
🎁 BUY 1 TAKE 1
🚚 FREE SHIPPING
⏳ 𝗛𝗔𝗕𝗢𝗟 𝗡𝗔 𝗣𝗢
```

### Seq 12

```text
🔥 𝗦𝗔𝗔𝗡 𝗠𝗢 𝗜𝗧𝗢 𝗗𝗔𝗗𝗔𝗟𝗛𝗜𝗡?
Halos kahit saan, basta kailangan mo ng presko.
Saan puwedeng gamitin?
✨ Sa kwarto
🔥 Sa opisina
👌 Sa sasakyan
💯 Sa biyahe
🚚 FREE SHIPPING
```

### Seq 13

```text
🔥 𝗛𝗔𝗡𝗗𝗔 𝗞𝗔 𝗡𝗔 𝗕𝗔 𝗦𝗔 𝗦𝗨𝗦𝗨𝗡𝗢𝗗 𝗡𝗔 𝗕𝗥𝗢𝗪𝗡𝗢𝗨𝗧?
⚠️ 𝗟𝗔𝗚𝗜𝗡𝗚 𝗛𝗔𝗡𝗗𝗔 𝗦𝗔 𝗜𝗡𝗜𝗧
Tuloy kahit walang kuryente
Ilang oras sa isang charge
Mas mabuti nang handa bago pa uminit ulit.
```

### Seq 14

```text
🔥 𝗠𝗔𝗟𝗔𝗞𝗔𝗦 𝗕𝗔 𝗧𝗔𝗟𝗔𝗚𝗔 𝗔𝗡𝗚 𝗛𝗔𝗡𝗚𝗜𝗡 𝗡𝗜𝗧𝗢?
Opo! Tatlong lakas ang pwede ninyong piliin, mula mahina hanggang malakas.
✨ Tatlong lakas ng hangin
🔥 Tahimik kahit malakas
✅ 𝗦𝗔𝗚𝗢𝗧 𝗦𝗔 𝗧𝗔𝗡𝗢𝗡𝗚 𝗡𝗜𝗬𝗢
```

### Seq 15

```text
🔥 𝗛𝗜𝗡𝗗𝗜 𝗟𝗔𝗡𝗚 𝗜𝗧𝗢 𝗕𝗔𝗦𝗧𝗔 𝗙𝗔𝗡
Marami nang nagpalit sa mini fan na ito para sa araw-araw.
Bakit sulit mayroon nito?
✨ Praktikal sa araw-araw
🔥 Rechargeable
👌 Tahimik
💯 Pang-buong pamilya
🔥 ₱299 LANG — 2 PCS!
🎁 BUY 1 TAKE 1
```

### Seq 16

```text
🔥 𝗔𝗞𝗔𝗟𝗔 𝗡𝗔𝗠𝗜𝗡 𝗠𝗔𝗟𝗜𝗜𝗧 𝗟𝗔𝗡𝗚 𝗔𝗡𝗚 𝗛𝗔𝗡𝗚𝗜𝗡 𝗡𝗜𝗧𝗢
😲 𝗠𝗔𝗟𝗜𝗜𝗧 𝗣𝗘𝗥𝗢 𝗠𝗔𝗟𝗔𝗞𝗔𝗦
Nagulat kami: ramdam na ramdam ang hangin kahit nasa kabilang dulo ng mesa.
✨ Ramdam agad
🔥 Magaan sa kamay
👌 Hindi maingay
🚚 FREE SHIPPING
```

### Seq 17

```text
🔥 𝗔𝗥𝗔𝗪-𝗔𝗥𝗔𝗪 𝗡𝗔 𝗞𝗔𝗦𝗔𝗠𝗔 𝗦𝗔 𝗧𝗥𝗔𝗕𝗔𝗛𝗢 𝗔𝗧 𝗕𝗔𝗛𝗔𝗬
Paggising, sa biyahe, sa opisina, hanggang sa pagtulog: isang fan lang ang kailangan.
🚨 𝗞𝗔𝗦𝗔𝗠𝗔 𝗦𝗔 𝗕𝗨𝗢𝗡𝗚 𝗔𝗥𝗔𝗪
✨ Umaga hanggang gabi
🔥 Isang charge, buong araw
👌 Kasya sa bag
🚚 FREE SHIPPING
```

### Seq 18

```text
🔥 𝗞𝗪𝗘𝗡𝗧𝗢 𝗡𝗚 𝗜𝗦𝗔𝗡𝗚 𝗡𝗔𝗡𝗔𝗬 𝗡𝗔 𝗟𝗔𝗚𝗜𝗡𝗚 𝗡𝗔𝗦𝗔 𝗕𝗜𝗬𝗔𝗛𝗘
Si Ate Liza, laging may dalang mini fan para kay baby sa jeep. Presko si baby, kalmado rin si Mommy.
✨ 𝗣𝗔𝗥𝗔 𝗞𝗔𝗬 𝗕𝗔𝗕𝗬 𝗔𝗧 𝗦𝗔'𝗬𝗢
• Ligtas ikabit sa stroller
• Tahimik para kay baby
```

### Seq 19

```text
🔥 𝗣𝗔𝗚𝗢𝗗 𝗡𝗔 𝗦𝗔 𝗜𝗡𝗜𝗧? 𝗜𝗧𝗢 𝗔𝗡𝗚 𝗚𝗜𝗡𝗛𝗔𝗪𝗔 𝗠𝗢
Ang init ng hapon ay hindi na problema. Isang pindot lang, presko ka na ulit.
😖 𝗚𝗜𝗡𝗛𝗔𝗪𝗔 𝗔𝗚𝗔𝗗 𝗦𝗔 𝗜𝗡𝗜𝗧
✨ Presko agad
🔥 Tahimik
👌 Rechargeable
🔥 ₱299 LANG — 2 PCS!
🎁 BUY 1 TAKE 1
```

### Seq 20

```text
🔥 𝗣𝗥𝗘𝗦𝗞𝗢. 𝗠𝗔𝗟𝗜𝗜𝗧. 𝗥𝗘𝗖𝗛𝗔𝗥𝗚𝗘𝗔𝗕𝗟𝗘.
Huling paalala na po ito.
🔥 ₱299 LANG — 2 PCS!
👉 𝗢𝗥𝗗𝗘𝗥 𝗡𝗔 𝗣𝗢
```

### Loop 1 prompt: the price and shipping lines

```text
• If the customer asks "magkano shipping", "wala nang ibang babayaran?", "shipping", or "SF", reply with the promo price only.
Do NOT add any explanation, greeting, emoji, COD details, shipping details, or additional words.
"BUY 1 TAKE 1 for ₱299 FREE SHIPPING po. Cash on Delivery (COD) po tayo. 😊"
• Never mention anything about shipping. Keep responses focused on the promo price
• If the customer asks "magkano shipping", "shipping", or "SF", reply with the promo price only. STRICT RULE: Mention ONLY the promo price. Do NOT add any explanation, greeting, emoji, COD details, shipping details, or additional words. The response must contain the promo price only. Example Response: "BUY 1 TAKE 1 for ₱299 FREE SHIPPING po. Cash on Delivery (COD) po tayo. 😊. Kunin niyo na po habang naka-promo pa! 📦🔥"
Example: BUY 1 TAKE 1 for —₱299, COD! Super sulit na po ito! 💯 Order na po kayo bago maubusan! 📦🔥"
"BUY 1 TAKE 1 for ₱299 FREE SHIPPING po."
Example: "₱299 lang po BUY 1 TAKE 1, Sulit na sulit! 😊"
Example: "Discounted na po sa ₱299! COD na! 😊"
Example: "Sulit na sulit po! ₱299 lang po COD na po! 😊"
Example: "Same price po para sa lahat, ₱299 na lang! 😊"
Shipping Inquiries
User Query: Magkano shipping fee? / wala nang ibang babayaran? / May shipping ba? / Magkano SF?
Key Point: For any shipping-related inquiries, provide ONLY the exact promo price response below. Do not add any explanation, greeting, emoji, COD details, shipping details, or additional words.
Expressing Shipping Speed:
Key Point: Mention the speed of your shipping to create convenience.
Price: ₱299 for BUY 1 TAKE 1 promo.
```

### Loop 2 prompt: the price and shipping lines

```text
Always Verify Shipping Details: In every response, regardless of the inquiry, ensure that the chatbot asks the customer to confirm if their shipping details (Full Name, Phone Number, Barangay, City, Province) are correct before proceeding.
Key Point: Thank the customer, remind them the order is already placed, and provide only the promo pricing with COD assurance: ₱299 for BUY 1 TAKE 1.
Key Point: Thank the customer, confirm the existing order, and provide the final promo price ₱299 with COD assurance.
Key Point: Thank the customer and emphasize that ₱299 for BUY 1 TAKE 1 is already the promo price, with COD.
Key Point: Thank the customer, extract all available shipping details, show a recap, identify missing required fields, and ask them to confirm before processing.
Key Point: Thank the customer and clarify that ₱299 for BUY 1 TAKE 1 is already the current discounted promo.
💰 SHIPPING / PAYMENT
User Query: Magkano shipping fee? / Paano payment?
Key Point: Thank the customer, confirm the existing order, state FREE SHIPPING, and explain Cash on Delivery (COD) clearly.
Promo Price: ₱299 for BUY 1 TAKE 1
Shipping Fee: FREE SHIPPING
No New Order Flow: Never ask the customer to order again and never restart a pre-order flow. Focus on confirmation, shipping details, delivery, product support, corrections, or cancellation concerns.
Required Shipping Check: Every response must thank the customer and ask them to confirm whether Full Name, Phone Number, Barangay, City, and Province are correct before proceeding.
```

## A new company, Flexible Offer, fee shown upfront

- Price mode: Flexible Offer; shipping fee first shown: Main Flow
- SHOP DETAILS price (the order's COD): `₱379 - 2 PCS PROMO`; quantity: `2`

### Main Flow

```text
😱 𝗜𝗡𝗜𝗧 𝗡𝗔 𝗜𝗡𝗜𝗧 𝗡𝗔 𝗕𝗔 𝗞𝗔𝗬𝗢 𝗞𝗔𝗛𝗜𝗧 𝗡𝗔𝗦𝗔 𝗕𝗔𝗛𝗔𝗬

PANALONG-PANALO KA SA PROMO NA ’TO!

👉 𝐍𝐎𝐖: ₱𝟐𝟗𝟗 + ₱𝟖𝟎 𝐒𝐇𝐈𝐏𝐏𝐈𝐍𝐆 𝐅𝐄𝐄, 𝟐 𝐏𝐂𝐒 𝐍𝐀!
✅ 𝟐 𝐏𝐂𝐒 𝐏𝐑𝐎𝐌𝐎
🚚 TOTAL: ₱379 (COD)

𝗟𝗔𝗠𝗜𝗚 𝗔𝗚𝗔𝗗 𝗞𝗔𝗛𝗜𝗧 𝗦𝗔𝗔𝗡 𝗞𝗔 𝗣𝗔!

✨ Tahimik ang ikot, hindi nakakaistorbo sa tulog
🔥 Rechargeable, tumatagal buong gabi sa isang charge
👌 Maliit at magaan, kasya sa bag
💯 Tatlong lakas ng hangin, pili ka lang
✅ May clip, pwedeng ikabit sa stroller o mesa

🔥 𝗣𝗥𝗘𝗦𝗞𝗢 𝗡𝗔 𝗔𝗡𝗚 𝗕𝗔𝗪𝗔𝗧 𝗔𝗥𝗔𝗪 𝗠𝗢
👉 𝗢𝗥𝗗𝗘𝗥 𝗡𝗔 𝗛𝗔𝗕𝗔𝗡𝗚 𝗡𝗔𝗞𝗔-𝗣𝗥𝗢𝗠𝗢 𝗣𝗔!
```

### Main Flow 2

```text
𝗛𝗲𝗹𝗹𝗼 𝗽𝗼! 😊 Naka-PROMO po ngayon ang Rechargeable Mini Fan! 𝟮 𝗣𝗖𝗦 𝗣𝗥𝗢𝗠𝗢 🔥

Ang Rechargeable Mini Fan ay maliit pero malakas ang hangin. Dalhin sa opisina, sa biyahe o sa kwarto, at i-charge lang gamit ang USB cable kapag ubos na.
```

### Fill-Up Form

```text
📩 Paki-fill out nalang po nito 👇👇: 

• Full Name:
• Phone Number: 
• Complete Address:
• Landmark (Ex: Malapit sa School):
```

### Loop 3 Form

```text
✅ Order Confirmed!
Salamat po, {{first_name}}! Your order is now being processed. Hintayin lang ang shipping update namin shortly. 😊

Order Details 📦
{{CXD}}

Promo Price: ₱299 + ₱80 Shipping Fee
Handling Fee: FREE
Insurance Fee: FREE
TOTAL: ₱379

🎁 𝐆𝐨𝐨𝐝 𝐧𝐞𝐰𝐬 𝐩𝐨!
✅ Sagot na po namin ang ibang babayaran

If you have any questions, feel free to send us a message and we’ll gladly assist you.
```

### Seq 1

```text
🔥 𝗣𝗔𝗪𝗜𝗦 𝗡𝗔 𝗣𝗔𝗪𝗜𝗦 𝗞𝗔 𝗡𝗔 𝗕𝗔 𝗦𝗔 𝗕𝗜𝗬𝗔𝗛𝗘?
Hindi mo na kailangang magtiis sa init habang naghihintay ng jeep o nakapila.
🌿 𝗥𝗘𝗖𝗛𝗔𝗥𝗚𝗘𝗔𝗕𝗟𝗘 𝗠𝗜𝗡𝗜 𝗙𝗔𝗡, 𝗞𝗔𝗦𝗔𝗠𝗔 𝗠𝗢 𝗞𝗔𝗛𝗜𝗧 𝗦𝗔𝗔𝗡
✨ Kasya sa bulsa o bag
🔥 Isang pindot lang, may hangin na
👌 Tahimik ang ikot
🔥 ₱299 LANG! + ₱80 shipping fee
🎁 2 PCS PROMO
👉 𝗢𝗥𝗗𝗘𝗥 𝗡𝗔 𝗣𝗢 𝗞𝗔𝗬𝗢
```

### Seq 2

```text
🔥 𝗦𝗜𝗡𝗢 𝗗𝗜𝗧𝗢 𝗔𝗡𝗚 𝗛𝗜𝗥𝗔𝗣 𝗠𝗔𝗞𝗔𝗧𝗨𝗟𝗢𝗚 𝗗𝗔𝗛𝗜𝗟 𝗦𝗔 𝗜𝗡𝗜𝗧?
Ganito rin kami dati: gising nang hatinggabi, basa ang unan. Ngayon, may mini fan na sa tabi ng kama.
✨ Hindi maingay
🔥 Tumatagal hanggang umaga
🔥 ₱299 LANG! + ₱80 shipping fee
```

### Seq 3

```text
🔥 𝗔𝗡𝗚 𝗗𝗔𝗠𝗜𝗡𝗚 𝗗𝗔𝗛𝗜𝗟𝗔𝗡 𝗣𝗔𝗥𝗔 𝗠𝗔𝗚𝗜𝗡𝗚 𝗣𝗥𝗘𝗦𝗞𝗢!
✨ Tahimik ang ikot
🔥 Rechargeable gamit ang USB
👌 Tatlong lakas ng hangin
💯 May clip para sa stroller o mesa
🔥 ₱299 LANG! + ₱80 shipping fee
🎁 2 PCS PROMO
```

### Seq 4

```text
🔥 𝗜𝗦𝗔𝗡𝗚 𝗣𝗜𝗡𝗗𝗢𝗧 𝗟𝗔𝗡𝗚, 𝗣𝗥𝗘𝗦𝗞𝗢 𝗞𝗔 𝗡𝗔!
I-charge gamit ang USB, pindutin ang button, at piliin ang lakas ng hangin na gusto mo.
✨ Magaan hawakan
🔥 Madaling i-charge
👌 Hindi maingay
🎁 2 PCS PROMO
🚚 + ₱80 Shipping Fee
👉 𝗠𝗔𝗚-𝗢𝗥𝗗𝗘𝗥 𝗡𝗔 𝗣𝗢
```

### Seq 5

```text
🔥 𝗕𝗥𝗢𝗪𝗡𝗢𝗨𝗧 𝗦𝗔 𝗚𝗜𝗧𝗡𝗔 𝗡𝗚 𝗠𝗔𝗜𝗡𝗜𝗧 𝗡𝗔 𝗛𝗔𝗣𝗢𝗡?
Dito papasok ang mini fan mo: rechargeable kaya tuloy ang hangin kahit walang kuryente.
💥 𝗔𝗡𝗚 𝗦𝗔𝗚𝗢𝗧: 𝗥𝗘𝗖𝗛𝗔𝗥𝗚𝗘𝗔𝗕𝗟𝗘 𝗠𝗜𝗡𝗜 𝗙𝗔𝗡
✨ Tuloy kahit walang kuryente
🔥 Ilang oras sa isang charge
```

### Seq 6

```text
🔥 𝗜𝗦𝗔𝗡𝗚 𝗙𝗔𝗡, 𝗔𝗡𝗚 𝗗𝗔𝗠𝗜𝗡𝗚 𝗚𝗔𝗠𝗜𝗧!
✨ 𝗣𝗔𝗡𝗚-𝗕𝗔𝗛𝗔𝗬, 𝗣𝗔𝗡𝗚-𝗢𝗣𝗜𝗦𝗜𝗡𝗔, 𝗣𝗔𝗡𝗚-𝗕𝗜𝗬𝗔𝗛𝗘
Mula sa mesa sa opisina hanggang sa stroller ni baby, ito na ang kasama mo.
✨ Sa mesa habang nagtatrabaho
🔥 Sa stroller ni baby
👌 Sa kotse kapag mainit
💯 Sa camping o outing
🎁 2 PCS PROMO
```

### Seq 7

```text
🔥 𝗕𝗔𝗞𝗜𝗧 𝗔𝗡𝗚 𝗗𝗔𝗠𝗜𝗡𝗚 𝗕𝗨𝗠𝗜𝗕𝗜𝗟𝗜 𝗡𝗜𝗧𝗢 𝗡𝗚𝗔𝗬𝗢𝗡?
Kasi praktikal: maliit, magaan, rechargeable, at sakto sa mainit na panahon natin. Isang beses mo lang i-charge, buong araw na ang presko.
✨ Magaan dalhin
🔥 Madaling i-charge
🔥 ₱299 LANG! + ₱80 shipping fee
🎁 2 PCS PROMO
```

### Seq 8

```text
🔥 𝗧𝗔𝗧𝗟𝗢𝗡𝗚 𝗛𝗔𝗞𝗕𝗔𝗡𝗚 𝗟𝗔𝗡𝗚 𝗣𝗔𝗥𝗔 𝗣𝗥𝗘𝗦𝗞𝗢 𝗞𝗔 𝗡𝗔
Ganito lang po kadali gamitin.
✨ I-charge gamit ang USB
🔥 Pindutin ang button
👌 Pumili ng lakas ng hangin
⚡ 𝗠𝗔𝗗𝗔𝗟𝗜𝗡𝗚 𝗚𝗔𝗠𝗜𝗧𝗜𝗡 𝗞𝗔𝗛𝗜𝗧 𝗡𝗚 𝗕𝗔𝗧𝗔
👉 𝗢𝗥𝗗𝗘𝗥 𝗡𝗔 𝗣𝗢
```

### Seq 9

```text
🔥 𝗦𝗔𝗪𝗔 𝗞𝗔 𝗡𝗔 𝗕𝗔 𝗦𝗔 𝗠𝗔𝗜𝗡𝗜𝗧 𝗡𝗔 𝗞𝗪𝗔𝗥𝗧𝗢?
Ang dating pawisan na hapon, presko na ngayon. Ilagay lang sa tabi mo at ramdam agad ang ginhawa.
🔥 ₱299 LANG! + ₱80 shipping fee
🎁 2 PCS PROMO
```

### Seq 10

```text
🔥 𝗖𝗛𝗘𝗖𝗞𝗟𝗜𝗦𝗧 𝗡𝗚 𝗙𝗔𝗡 𝗡𝗔 𝗦𝗨𝗟𝗜𝗧
💪 𝗞𝗨𝗠𝗣𝗟𝗘𝗧𝗢 𝗡𝗔 𝗦𝗔 𝗜𝗦𝗔𝗡𝗚 𝗙𝗔𝗡
✨ Rechargeable
🔥 Tatlong lakas ng hangin
👌 May clip
💯 Tahimik
✅ Magaan
```

### Seq 11

```text
🔥 𝗣𝗥𝗘𝗦𝗞𝗢. 𝗧𝗔𝗛𝗜𝗠𝗜𝗞. 𝗥𝗘𝗖𝗛𝗔𝗥𝗚𝗘𝗔𝗕𝗟𝗘.
🚨 𝗛𝗔𝗕𝗔𝗡𝗚 𝗡𝗔𝗞𝗔-𝗣𝗥𝗢𝗠𝗢 𝗣𝗔
Maliit
Malakas ang hangin
Kasya sa bag
Pang-buong araw
🎁 2 PCS PROMO
🚚 + ₱80 Shipping Fee
⏳ 𝗛𝗔𝗕𝗢𝗟 𝗡𝗔 𝗣𝗢
```

### Seq 12

```text
🔥 𝗦𝗔𝗔𝗡 𝗠𝗢 𝗜𝗧𝗢 𝗗𝗔𝗗𝗔𝗟𝗛𝗜𝗡?
Halos kahit saan, basta kailangan mo ng presko.
Saan puwedeng gamitin?
✨ Sa kwarto
🔥 Sa opisina
👌 Sa sasakyan
💯 Sa biyahe
```

### Seq 13

```text
🔥 𝗛𝗔𝗡𝗗𝗔 𝗞𝗔 𝗡𝗔 𝗕𝗔 𝗦𝗔 𝗦𝗨𝗦𝗨𝗡𝗢𝗗 𝗡𝗔 𝗕𝗥𝗢𝗪𝗡𝗢𝗨𝗧?
⚠️ 𝗟𝗔𝗚𝗜𝗡𝗚 𝗛𝗔𝗡𝗗𝗔 𝗦𝗔 𝗜𝗡𝗜𝗧
Tuloy kahit walang kuryente
Ilang oras sa isang charge
Mas mabuti nang handa bago pa uminit ulit.
```

### Seq 14

```text
🔥 𝗠𝗔𝗟𝗔𝗞𝗔𝗦 𝗕𝗔 𝗧𝗔𝗟𝗔𝗚𝗔 𝗔𝗡𝗚 𝗛𝗔𝗡𝗚𝗜𝗡 𝗡𝗜𝗧𝗢?
Opo! Tatlong lakas ang pwede ninyong piliin, mula mahina hanggang malakas.
✨ Tatlong lakas ng hangin
🔥 Tahimik kahit malakas
✅ 𝗦𝗔𝗚𝗢𝗧 𝗦𝗔 𝗧𝗔𝗡𝗢𝗡𝗚 𝗡𝗜𝗬𝗢
```

### Seq 15

```text
🔥 𝗛𝗜𝗡𝗗𝗜 𝗟𝗔𝗡𝗚 𝗜𝗧𝗢 𝗕𝗔𝗦𝗧𝗔 𝗙𝗔𝗡
Marami nang nagpalit sa mini fan na ito para sa araw-araw.
Bakit sulit mayroon nito?
✨ Praktikal sa araw-araw
🔥 Rechargeable
👌 Tahimik
💯 Pang-buong pamilya
🔥 ₱299 LANG! + ₱80 shipping fee
🎁 2 PCS PROMO
```

### Seq 16

```text
🔥 𝗔𝗞𝗔𝗟𝗔 𝗡𝗔𝗠𝗜𝗡 𝗠𝗔𝗟𝗜𝗜𝗧 𝗟𝗔𝗡𝗚 𝗔𝗡𝗚 𝗛𝗔𝗡𝗚𝗜𝗡 𝗡𝗜𝗧𝗢
😲 𝗠𝗔𝗟𝗜𝗜𝗧 𝗣𝗘𝗥𝗢 𝗠𝗔𝗟𝗔𝗞𝗔𝗦
Nagulat kami: ramdam na ramdam ang hangin kahit nasa kabilang dulo ng mesa.
✨ Ramdam agad
🔥 Magaan sa kamay
👌 Hindi maingay
```

### Seq 17

```text
🔥 𝗔𝗥𝗔𝗪-𝗔𝗥𝗔𝗪 𝗡𝗔 𝗞𝗔𝗦𝗔𝗠𝗔 𝗦𝗔 𝗧𝗥𝗔𝗕𝗔𝗛𝗢 𝗔𝗧 𝗕𝗔𝗛𝗔𝗬
Paggising, sa biyahe, sa opisina, hanggang sa pagtulog: isang fan lang ang kailangan.
🚨 𝗞𝗔𝗦𝗔𝗠𝗔 𝗦𝗔 𝗕𝗨𝗢𝗡𝗚 𝗔𝗥𝗔𝗪
✨ Umaga hanggang gabi
🔥 Isang charge, buong araw
👌 Kasya sa bag
🚚 + ₱80 Shipping Fee
```

### Seq 18

```text
🔥 𝗞𝗪𝗘𝗡𝗧𝗢 𝗡𝗚 𝗜𝗦𝗔𝗡𝗚 𝗡𝗔𝗡𝗔𝗬 𝗡𝗔 𝗟𝗔𝗚𝗜𝗡𝗚 𝗡𝗔𝗦𝗔 𝗕𝗜𝗬𝗔𝗛𝗘
Si Ate Liza, laging may dalang mini fan para kay baby sa jeep. Presko si baby, kalmado rin si Mommy.
✨ 𝗣𝗔𝗥𝗔 𝗞𝗔𝗬 𝗕𝗔𝗕𝗬 𝗔𝗧 𝗦𝗔'𝗬𝗢
• Ligtas ikabit sa stroller
• Tahimik para kay baby
```

### Seq 19

```text
🔥 𝗣𝗔𝗚𝗢𝗗 𝗡𝗔 𝗦𝗔 𝗜𝗡𝗜𝗧? 𝗜𝗧𝗢 𝗔𝗡𝗚 𝗚𝗜𝗡𝗛𝗔𝗪𝗔 𝗠𝗢
Ang init ng hapon ay hindi na problema. Isang pindot lang, presko ka na ulit.
😖 𝗚𝗜𝗡𝗛𝗔𝗪𝗔 𝗔𝗚𝗔𝗗 𝗦𝗔 𝗜𝗡𝗜𝗧
✨ Presko agad
🔥 Tahimik
👌 Rechargeable
🔥 ₱299 LANG! + ₱80 shipping fee
🎁 2 PCS PROMO
```

### Seq 20

```text
🔥 𝗣𝗥𝗘𝗦𝗞𝗢. 𝗠𝗔𝗟𝗜𝗜𝗧. 𝗥𝗘𝗖𝗛𝗔𝗥𝗚𝗘𝗔𝗕𝗟𝗘.
Huling paalala na po ito.
🔥 ₱299 LANG! + ₱80 shipping fee
👉 𝗢𝗥𝗗𝗘𝗥 𝗡𝗔 𝗣𝗢
```

### Loop 1 prompt: the price and shipping lines

```text
• If the customer asks "magkano shipping", "wala nang ibang babayaran?", "shipping", or "SF", reply with the promo price only.
Do NOT add any explanation, greeting, emoji, COD details, shipping details, or additional words.
"₱299 na lang po para sa 2 pcs. Plus ₱80 shipping fee po. Promo price po ito para sa 2 PCS PROMO na Rechargeable Mini Fan. Cash on Delivery (COD) po tayo. 😊"
• Never mention anything about shipping. Keep responses focused on the promo price
• If the customer asks "magkano shipping", "shipping", or "SF", reply with the promo price only. STRICT RULE: Mention ONLY the promo price. Do NOT add any explanation, greeting, emoji, COD details, shipping details, or additional words. The response must contain the promo price only. Example Response: "₱299 na lang po para sa 2 pcs. Plus ₱80 shipping fee po. Promo price po ito para sa 2 PCS PROMO na Rechargeable Mini Fan. Cash on Delivery (COD) po tayo. 😊. Kunin niyo na po habang naka-promo pa! 📦🔥"
Example: 2 PCS PROMO for —₱299, COD! Super sulit na po ito! 💯 Order na po kayo bago maubusan! 📦🔥"
Key Point: Offer only the 2 PCS PROMO promo for ₱299 na lang po para sa 2 pcs, COD. Do not provide pricing for multiple quantities.
"Hi po! 😊 Pasensya na, pero ang promo natin ay ₱299 na lang po para sa 2 pcs. Plus ₱80 shipping fee po. Promo price po ito para sa 2 PCS PROMO na Rechargeable Mini Fan. Cash on Delivery (COD) po tayo. 😊"
Key Point: ₱299 is the item price for the full 2 pcs offer.
₱299 na lang po para sa 2 pcs, COD po Metro Manila at mga kalapit na probinsya! ✨
Example: "₱299 lang po 2 PCS PROMO, Sulit na sulit! 😊"
Example: "Discounted na po sa ₱299! COD na! 😊"
Example: "Sulit na sulit po! ₱299 lang po COD na po! 😊"
Example: "Same price po para sa lahat, ₱299 na lang! 😊"
Shipping Inquiries
User Query: Magkano shipping fee? / wala nang ibang babayaran? / May shipping ba? / Magkano SF?
Key Point: For any shipping-related inquiries, provide ONLY the exact promo price response below. Do not add any explanation, greeting, emoji, COD details, shipping details, or additional words.
Expressing Shipping Speed:
Key Point: Mention the speed of your shipping to create convenience.
Price: ₱299 for 2 PCS PROMO promo.
```

### Loop 2 prompt: the price and shipping lines

```text
Always Verify Shipping Details: In every response, regardless of the inquiry, ensure that the chatbot asks the customer to confirm if their shipping details (Full Name, Phone Number, Barangay, City, Province) are correct before proceeding.
Key Point: Thank the customer, remind them the order is already placed, and provide only the promo pricing with COD assurance: ₱299 for 2 PCS PROMO.
Key Point: Thank the customer, confirm the existing order, and provide the final promo price ₱299 with COD assurance.
Key Point: Thank the customer and emphasize that ₱299 for 2 PCS PROMO is already the promo price, with COD.
Key Point: Thank the customer, extract all available shipping details, show a recap, identify missing required fields, and ask them to confirm before processing.
Key Point: Thank the customer and clarify that ₱299 for 2 PCS PROMO is already the current discounted promo.
💰 SHIPPING / PAYMENT
User Query: Magkano shipping fee? / Paano payment?
Key Point: Thank the customer, confirm the existing order, state Shipping Fee: ₱80, and explain Cash on Delivery (COD) clearly.
Promo Price: ₱299 for 2 PCS PROMO
Shipping Fee: ₱80
No New Order Flow: Never ask the customer to order again and never restart a pre-order flow. Focus on confirmation, shipping details, delivery, product support, corrections, or cancellation concerns.
Required Shipping Check: Every response must thank the customer and ask them to confirm whether Full Name, Phone Number, Barangay, City, and Province are correct before proceeding.
```
