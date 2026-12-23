# Hesabe for OpenCart 3 and OpenCart 4

The extension adds Hesabe to an OpenCart checkout. Each payment method on your Hesabe
account is its own entry on the checkout: KNET, credit or debit card, American Express,
Apple Pay, Google Pay, Samsung Pay and Deema. A setting picks which of them are listed,
or replaces them with one entry that opens Hesabe's payment page with every method.

The shopper pays on Hesabe's page (KNET's own page for KNET, Deema's for Deema) and comes
back to the shop.
An order is marked paid only after Hesabe confirms the payment, in its answer to the
Transaction Enquiry or in a webhook it signed. An order that is not paid stays out of the
order list.

There are two packages, one per OpenCart line. Both do the same and share their payment
code (`core/`).

| Package | OpenCart | Run on |
|---|---|---|
| [`opencart-4/hesabe.ocmod.zip`](opencart-4/hesabe.ocmod.zip) | 4.1 | 4.1.0.4 with PHP 8.3 |
| [`opencart-3/hesabe.ocmod.zip`](opencart-3/hesabe.ocmod.zip) | 3.0 | 3.0.5.1 with PHP 8.3, 3.0.3.8 with PHP 7.4 |

Every payment in this guide was made on Hesabe's sandbox in December 2026.
[What was run](#what-was-run) lists each one, and what was not run.

## What you need before starting

1. A Hesabe merchant account. From the Hesabe **Merchant Panel → Profile → Merchant
   Keys** you need four values: the Merchant Code, the Access Code, the Secret Key (32
   characters) and the IV Key (16 characters). The sandbox and production each have their
   own four.
2. The payment methods you want, enabled on that account. Hesabe enables them:
   support@hesabe.com.
3. An OpenCart administrator who may install extensions.
4. PHP with the `curl` and `openssl` extensions, which OpenCart itself asks for.
5. For the webhook, a shop that Hesabe can reach from the internet. A shop on `localhost`
   still takes payments, through the shopper's return.

## Step 1. Download the package for your OpenCart

Download `hesabe.ocmod.zip` from `opencart-4/` for OpenCart 4.1, or from `opencart-3/` for
OpenCart 3.0.

Keep the file name. OpenCart 4 names an extension after its file, so a copy that the
browser saved as `hesabe.ocmod (1).zip` installs under another name and its pages are not
found.

## Step 2. Install it

### OpenCart 4

1. Open **Extensions → Installer**, press the upload button and choose
   `hesabe.ocmod.zip`. **Hesabe** appears in the list.
2. Press the green **Install** button on its row.

   ![The installer with Hesabe installed](docs/screenshots/oc4-1-installer.png)

3. Open **Extensions → Extensions** and choose **Payments** in the list of types.
4. Press the green **Install** button on the **Hesabe** row, then the blue **Edit**
   button.

   ![Hesabe in the list of payment extensions](docs/screenshots/oc4-2-payments.png)

### OpenCart 3

1. Open **Extensions → Installer**, press **Upload** and choose `hesabe.ocmod.zip`. The
   progress bar ends with "Success: You have modified extensions!".

   ![The installer after the upload](docs/screenshots/oc3-1-installer.png)

2. Open **Extensions → Extensions** and choose **Payments**.
3. Press the green **Install** button on the **Hesabe** row, then the blue **Edit**
   button.

   ![Hesabe and its payment methods in the list of payment extensions](docs/screenshots/oc3-2-payments.png)

OpenCart 3 shows one entry on the checkout for each payment extension. So that each
payment method is its own entry, the list has a row for each: **Hesabe: KNET**, **Hesabe:
Credit or debit card** and so on (extension codes `hesabe_method_knet`,
`hesabe_method_card`, ...). Installing **Hesabe** installs them, and its settings page
switches them on and off. Their own **Edit** buttons open the same settings page.

On both versions the installation adds one table, `hesabe_checkout` with your table
prefix. It holds every payment session an order started.

## Step 3. Enter the keys and choose what the checkout shows

![The settings page on OpenCart 4](docs/screenshots/oc4-3-settings.png)

| Field | What to enter |
|---|---|
| Status | On, when the keys are in. |
| Environment | **Sandbox** (`sandbox.hesabe.com`) for test payments, **Production** (`api.hesabe.com`) for real ones. |
| Merchant Code | Digits. `842217` is Hesabe's public sandbox merchant. |
| Access Code | From the Merchant Panel. |
| Secret Key | 32 characters. |
| IV Key | 16 characters. |
| Checkout shows | **List each payment method**, or **One entry that opens Hesabe's payment page with every method**. |
| Payment methods | The methods to list. The checkout lists the ticked ones that the account has. |
| Paid order status | The status an order gets when Hesabe confirms its payment. **Processing** unless you choose another. |
| Geo Zone | Limits Hesabe to billing addresses in one geo zone. **All Zones** by default. |
| Sort Order | Where Hesabe sits among your other payment methods. |

Press **Save**. With the status on, saving tries the keys against Hesabe before anything
is stored: the extension starts a payment session of 1.000 KWD, never opens it, and reads
from it the payment methods your account has. Nothing is charged.

- When Hesabe accepts the keys, the page answers "The Hesabe settings are saved. Hesabe
  lists these payment methods for the account: ...". A ticked method that the account
  does not have is marked **Not on this Hesabe account** and is left off the checkout.
  After Hesabe enables a method for you, save the settings again.
- When Hesabe refuses them, nothing is saved and the page shows Hesabe's reason. A wrong
  Secret Key or IV Key answers "Hesabe did not accept the request (HTTP 401)". A wrong
  Access Code answers "Invalid merchant data provided. Authentication has failed. (code
  501)". Sandbox keys do not work on production, and the other way round.

The settings page is the same on OpenCart 3:

![The settings page on OpenCart 3](docs/screenshots/oc3-3-settings.png)

### What each checkout entry opens

| Entry | Hesabe payment type | The shopper lands on |
|---|---|---|
| KNET | `1` | KNET's page |
| Credit or debit card | `2` (MPGS) or `5` (CyberSource), whichever the account has | Hesabe's page with the card form |
| American Express | `7` or `8` | Hesabe's page with the card form |
| Apple Pay | `13`. Without it, the first of `9`, `10`, `14` that the account has | Hesabe's page with Apple Pay |
| Apple Pay (KNET) | `11`. Without it, `12` | Hesabe's page with Apple Pay (KNET) |
| Google Pay | `16` | Hesabe's page with Google Pay |
| Samsung Pay | `20` | Hesabe's page with Samsung Pay |
| Deema | `18` | Deema's page |
| The one entry | `0` | Hesabe's page with every method of the account |

Apple Pay is two entries, the two that Hesabe's own page lists. **Apple Pay** opens
payment type `13`, Hesabe's credit type for Apple Pay, and **Apple Pay (KNET)** opens
`11`, KNET debit: the two types Hesabe names for Apple Pay. On an account without `13`,
**Apple Pay** opens `9` (MPGS), `10` (CyberSource) or `14` (American Express). On one
without `11`, **Apple Pay (KNET)** opens `12` (KNET credit). Each entry is listed when
the account has one of its types. On the sandbox account on 23 December 2026 a session
of type `13` opens Hesabe's page with the Apple Pay button alone, and one of type `11`
with "Apple Pay (Knet only)" alone.

The Apple Pay entries, Google Pay and Samsung Pay are listed for every shopper, whatever
their device. Tick them when your shoppers can use them.

Deema is Hesabe's buy now, pay later method. It takes orders of 10.000 KWD or more, so
the checkout lists it from that total and leaves it out of a smaller order. The total is
compared in KWD. A shop whose default currency is another one has the total converted at
its own rate for KWD, and a shop without KWD among its currencies lists Deema for every
order.

Hesabe checks the amount again when the payment starts: on the sandbox in December 2026
it refuses 9.999 KWD and accepts 10.000 KWD, and it refuses 30.000 USD and accepts 40.000
USD. A shopper whose order Hesabe refuses for its amount stays on the checkout and reads
"This payment method is not available for the total of this order. Choose another
payment method."

## Step 4. Make a test payment

Set the environment to **Sandbox**, put a product in the cart and check out. Hesabe's
sandbox cards:

| Method | Card |
|---|---|
| KNET | `8888880000000001`, expiry `09/30`, PIN `1234` |
| Visa / Mastercard | `5123450000000008`, expiry `01/39`, CVV `100` |
| American Express, approved | `340000000002708`, expiry `09/30`, CVV `1000` |
| American Express, declined | `370000000000002`, expiry `09/30`, CVV `1000` |

Deema has no card of its own. Its sandbox page asks for the mobile number and the
six-digit code of a Deema test account, which Hesabe gives on request. Sign in, pick a
plan, choose KNET for the first instalment and pay it with the KNET test card. The order
has to be 10.000 KWD or more, or the checkout does not list Deema. The test account is
shared: when instalments of earlier test purchases are overdue, Deema asks for them
first, and the KNET test card pays those as well.

The Apple Pay, Google Pay and Samsung Pay entries open Hesabe's page, where paying needs
a device with that wallet.

On OpenCart 4 the payment methods are one group named **Hesabe**:

![The payment methods on the OpenCart 4 checkout](docs/screenshots/oc4-4-checkout.png)

On OpenCart 3 each is an entry of the payment step:

![The payment methods on the OpenCart 3 checkout](docs/screenshots/oc3-4-checkout.png)

Both pictures are of an order of 12.500 KWD. A smaller order has the same list without
Deema.

After a payment that Hesabe confirms, the shopper sees OpenCart's own "Your order has
been placed!" page, the cart is empty, and the order has the paid status with a line in
its history:

![The history of a paid order](docs/screenshots/oc4-5-order.png)

After a payment that failed or was cancelled, the shopper is told so and can pay again
from the checkout, with the cart as it was. The order stays out of the order list.

## Step 5. Go live

Change the environment to **Production**, replace the four values with your production
keys and save. The page answers with the methods of the production account. Make one
real payment of a small amount before you announce the method to your shoppers: no
production payment has gone through this extension yet.

## Orders and payments

- **A paid order** gets the paid order status, and OpenCart sends its usual order
  confirmation. The order's history says how Hesabe confirmed it: "Hesabe confirms the
  payment (customer return, token ..., payment ID ...)", or "(Hesabe webhook, token ...)"
  when the webhook was first. The token and the payment ID are how the Hesabe Merchant
  Panel names the payment; the order number is its order reference there.
- **An order that was not paid** stays what OpenCart calls a missing order. It is under
  **Sales → Orders** only when you filter by the order status **Missing Orders**. Its
  history has a line such as "Hesabe reports the payment failed (customer return, token
  ...)". No email is sent for it.
- **A shopper who pays and never comes back** is covered by Hesabe's webhook, which
  arrives within seconds of the payment and marks the order paid on its own.
- **A payment that does not fit its order** changes nothing. The order gets a history
  line that says what Hesabe reported, and OpenCart's error log gets the same line.
  This is the case for a payment of another amount than the order's total, a payment
  for an order that is no longer awaiting payment, and a second payment for an order
  that is already paid. Look the payment up in the Merchant Panel and refund it there
  or complete the order by hand.
- **OpenCart 4: a shopper whose order was paid while they were away** (the webhook paid
  it, the browser never came back) and who confirms the same checkout again is taken to
  the success page. No second payment is started.
- **An order OpenCart cannot complete** is not called paid. OpenCart sends the order's
  emails before it stores the new status, and a mail server that refuses them stops the
  order there (OpenCart 3.0 and 4.1). The shopper sees "Confirming your payment", the
  error log says why, and the order is completed the next time Hesabe reports the
  payment: when the shopper presses **Check again**, or with Hesabe's next webhook.
- **Deema.** The shopper pays Deema in instalments, the first one on Deema's page.
  Hesabe reports the order's whole amount as paid, and the order gets the paid status
  like any other (sandbox, December 2026: an order of 12.500 KWD, first instalment 6.250
  KWD).
- **Refunds** are made in the Hesabe Merchant Panel. Changing an order's status in
  OpenCart does not move money.
- **Currencies.** The payment is started in the order's currency. For a currency other
  than KWD, Hesabe charges the amount in dinars and the history line says so: "0.464 KWD
  charged for 1.500 USD".

## Languages

The texts the shopper reads are in English and Arabic. Arabic is used when the shop's
Arabic language has the code `ar`. For another code, such as `ar-sa`, copy the extension's
`catalog/language/ar` folder to a folder named after that code, beside it. The settings
page is in English.

The Arabic checkout entries and messages were seen on OpenCart 3.0.3.8. On OpenCart 4.1
only the result page was seen in Arabic.

## How it works

A payment passes through these files, in this order. Paths are those of the OpenCart 4
package; the OpenCart 3 package has the same files under `upload/`, with OpenCart 3's
`extension/payment/` folders.

| File | What it does |
|---|---|
| `catalog/model/payment/hesabe.php` | Lists the payment methods on the checkout, for the order's total. |
| `catalog/controller/payment/hesabe.php` | The confirm button, the way out to Hesabe (`confirm`), the way back (`callback`, `complete`) and the webhook (`webhook`). |
| `core/Gateway.php` | Starts the payment session and records it; handles the return and the webhook. |
| `core/Client.php`, `core/Crypt.php` | The calls to Hesabe: checkout, Transaction Enquiry, the account's methods. AES-256-CBC, as Hesabe's API asks. |
| `core/Webhook.php` | Checks the webhook's signature. |
| `core/Settlement.php` | Decides what a report from Hesabe does to an order. The only place an order is marked paid. |
| `core/OpenCartStore.php`, `core/Schema.php` | The order, its history, the per-order lock and the `hesabe_checkout` table. |
| `core/Methods.php`, `core/Settings.php` | The methods and their payment types; the rules of the settings page. |
| `admin/controller/payment/hesabe.php` | The settings page. |

Things that matter:

- **The outcome comes from Hesabe, never from the browser.** The shopper's return carries
  a key that names the payment session and nothing else that is believed. The extension
  then asks Hesabe's Transaction Enquiry what happened to the order.
- **Only a signed webhook is accepted.** Payments are started with checkout version
  `3.0`, so Hesabe signs its webhook: the `x-signature` header is an HMAC-SHA256 of the
  body's values, keyed with your Access Code. A webhook without a valid signature gets
  HTTP 401 and changes nothing.
- **A payment must be the order's own.** Hesabe finds payments by order number, and
  several shops on one Hesabe account can have the same order number. Each payment
  session's token is stored when it starts, and a payment counts only when its token is
  one of the order's. On the shared sandbox account the Transaction Enquiry held 126
  payments for order number 3 on 20 December 2026.
- **The amount must be the order's.** An order is marked paid when Hesabe reports the
  payment successful, the session was started for the order's present total and
  currency, and, in KWD, Hesabe's amount equals that total.
- **One at a time.** The return and the webhook often arrive in the same second. Each
  takes a lock on the order first, so the order is marked paid once.
- **Every confirmed payment is accounted for.** A shopper can pay two sessions of one
  order. The first payment that fits pays the order, and the other is written on the
  order as a second payment for a person to refund.
- **Nothing is sent twice.** Hesabe has no idempotency keys, so the checkout request is
  never repeated after a timeout.
- **OpenCart 4 keeps the shopper signed in.** Its session cookie is `SameSite=Strict` by
  default, and a browser holds such a cookie back on the way in from Hesabe. The return
  page therefore sets no cookie and passes the shopper on to a second page of the shop,
  where the browser sends the cookie again.
- **The keys stay on the server.** They are stored with OpenCart's settings, as every
  payment extension's are, and are never written to a log or a page. The Access Code,
  Secret Key and IV Key fields are password fields.

## What was run

On Hesabe's sandbox, account `842217`, in shops installed from OpenCart's release
archives, with the packages of this repository installed through **Extensions →
Installer**.

### Version 2.1.1, 23 December 2026

The two OpenCart 3 shops ran 2.1.0 and were updated by uploading the new package. In the
OpenCart 4.1 shop the extension was removed and installed again. Deema was paid with
Hesabe's test account for Deema, the first instalment by KNET.

| | OpenCart 4.1.0.4, PHP 8.3 | OpenCart 3.0.5.1, PHP 8.3 | OpenCart 3.0.3.8, PHP 7.4 |
|---|---|---|---|
| Remove, install, save the settings, read the account's methods | Pass | Not run | Not run |
| Update from 2.1.0: settings and entries kept | Not run | Pass | Pass |
| Orders under 10.000 KWD, the largest 9.500 or 9.000 KWD: Deema is not listed | Pass | Pass | Pass |
| Deema paid, order of 12.500 KWD | Pass | Pass | Not run |
| Deema paid, order of 10.000 KWD | Not run | Not run | Pass |
| Deema cancelled on Deema's page: the order stays unpaid, the cart is kept | Pass | Pass | Pass |
| Apple Pay opens Hesabe's page for type `13` | Pass | Pass | Pass |
| Apple Pay (KNET) opens Hesabe's page for type `11` | Pass | Pass | Pass |
| Google Pay, Samsung Pay entries open Hesabe's page | Pass | Pass | Pass |
| KNET paid | Pass | Pass | Pass |
| Visa / Mastercard paid | Pass | Pass | Pass |
| American Express paid | Pass | Pass | Pass |
| Shop in KWD, order paid in USD: no Deema at 30.88 USD (9.500 KWD), Deema paid at 40.63 USD | Pass | Not run | Not run |
| Shop in USD with a rate for KWD: no Deema at 31.50 USD, Deema paid at 40.50 USD | Pass | Pass | Not run |
| Order in USD that Hesabe counts as under 10.000 KWD: the message, the shopper stays | Not run | Not run | Pass |

The last row is a shop whose rate for USD was 1: an order of 12.000 KWD went to Hesabe
as 12.000 USD. In the row above it the shop's default currency was USD and its rate for
KWD 0.3077.

### Version 2.1.0, 22 December 2026

The OpenCart 3.0.3.8 shop ran 2.0.0 and was updated by uploading the new package. In the
other two the extension was removed and installed again. Version 2.1.0 listed Deema for
every order and opened Apple Pay with type `9`, which is what this table shows.

| | OpenCart 4.1.0.4, PHP 8.3 | OpenCart 3.0.5.1, PHP 8.3 | OpenCart 3.0.3.8, PHP 7.4 |
|---|---|---|---|
| Remove, install, save the settings, read the account's methods | Pass | Pass | Not run |
| Update from 2.0.0: settings and entries kept, new entries listed once ticked and saved | Not run | Not run | Pass |
| KNET paid | Pass | Pass | Pass |
| Visa / Mastercard paid | Pass | Pass | Pass |
| American Express paid | Pass | Pass | Pass |
| Apple Pay opens Hesabe's page for type `9`: Apple Pay and Apple Pay (Knet) | Pass | Pass | Pass |
| Apple Pay (KNET) opens Hesabe's page for type `11`: Apple Pay (Knet) alone | Pass | Pass | Pass |
| Google Pay, Samsung Pay entries open Hesabe's page | Pass | Pass | Pass |
| Deema, order under 10.000 KWD: the message, the shopper stays on the checkout | Pass | Pass | Pass |
| Deema, order of 12.000 KWD or more: Deema's sandbox page opens | Pass | Pass | Pass |
| Deema refused for the amount, then KNET paid on the same checkout | Pass | Pass | Not run |
| The new entries and Deema's message in Arabic | Not run | Not run | Pass |

### Version 2.0.0, 20 December 2026

Version 2.1.0 changed which entries the checkout lists and added one message. A payment
is confirmed the way it was in 2.0.0, and these rows were not run again unless the table
above has them.

| | OpenCart 4.1.0.4, PHP 8.3 | OpenCart 3.0.5.1, PHP 8.3 | OpenCart 3.0.3.8, PHP 7.4 |
|---|---|---|---|
| Install, save the settings, read the account's methods | Pass | Pass | Pass |
| Uninstall, delete, install again | Pass | Pass | Pass |
| Settings with a wrong Secret Key are refused | Pass | Pass | Pass |
| KNET paid | Pass | Pass | Pass |
| Visa / Mastercard paid | Pass | Pass | Pass |
| American Express paid | Pass | Pass | Pass |
| American Express declined, order stays unpaid | Pass | Pass | Pass |
| KNET cancelled on KNET's page | Pass | Pass | Pass |
| One entry, paid by card on Hesabe's page | Pass | Pass | Pass |
| Order in USD | Pass | Pass | Pass |
| Cart with a delivery charge | Pass | Pass | Not run |
| Shopper never returns, Hesabe's webhook pays the order | Pass | Pass | Not run |
| Return and webhook in the same second, paid once | Pass | Pass | Not run |
| Webhook with a wrong signature, token, order or amount changes nothing | Pass | Not run | Pass |
| Declined, then paid on a second try for the same order | Pass | Not run | Not run |
| Registered customer stays signed in | Pass | Not run | Not run |
| Mail server refuses the order's email: order held, then completed | Pass | Not run | Pass |
| Checkout entries and messages in Arabic | Not run | Not run | Pass |
| The 2020 KNET package installed beside it, then deleted | Not run | Not run | Pass |
| Apple Pay, Google Pay, Samsung Pay entries open Hesabe's page | Pass | Pass | Pass |

The two webhook rows were run with the shop behind a public HTTPS address, so the
webhooks are Hesabe's own. The row below them used webhooks written for the test and
signed with the sandbox Access Code. One of those also paid an OpenCart 4.1 order whose
shopper was still on KNET's page: confirming the checkout again led to the success page.

Not run anywhere:

- A payment with Apple Pay, Google Pay or Samsung Pay. Their entries open Hesabe's page
  for that method; nothing was paid there.
- Deema with a first instalment by card or Apple Pay, and a payment that Deema declines.
  Deema was paid with KNET for the first instalment, and cancelled on its page.
- A shop without KWD among its currencies.
- A Visa or Mastercard that is declined.
- Production.
- OpenCart 4.0, OpenCart 2, and a shop with several stores.
- The settings page in a language other than English.

The tests in `tests/run.php` (encryption against a second implementation, the webhook
signature, the settlement rules, the settings rules, the checkout's list for an order's
total, the language files) pass on every PHP from 7.4 to 8.5.

## If something goes wrong

- **"The settings were not saved, because the keys did not work with Hesabe."** The
  sentence that follows is Hesabe's reason. Check the four values and the environment.
- **A method is missing from the checkout.** It is not ticked, or the settings page
  marks it **Not on this Hesabe account**. Ask Hesabe to enable it, then save again.
  Deema is listed only for an order of 10.000 KWD or more.
- **No Hesabe entry at all.** The status is off, a key is empty, the cart holds a
  subscription or recurring product, or the billing address is outside the geo zone.
- **On OpenCart 3, a method's row was uninstalled by hand.** Save the Hesabe settings
  again: that installs it again.
- **"The payment could not be started."** Hesabe refused the payment session. The reason
  is in OpenCart's error log, in a line that starts with "Hesabe:".
- **"This payment method is not available for the total of this order."** Hesabe refused
  the session because the amount is outside the method's range (code 527 in the error
  log). Deema is the method that has one. The checkout leaves Deema out of an order under
  10.000 KWD, so this is an order in another currency that Hesabe counts as less in KWD
  than the shop does: check the shop's rates under **System → Localisation →
  Currencies**.
- **The shopper paid and the order is still missing.** The shopper did not come back and
  the webhook did not reach the shop. Hesabe must be able to reach the shop's address
  over the internet. Find the payment in the Merchant Panel by the order number, then
  give the missing order its status by hand.
- **"Confirming your payment"** is shown when Hesabe had no final answer yet. The page's
  **Check again** button asks Hesabe again.
- **The error log says "Hesabe confirms the payment ..., but OpenCart did not complete
  the order".** The words after it are OpenCart's reason, most often the mail settings
  under **System → Settings → Mail**. Correct them, then open the order's payment again
  with **Check again**, or give the missing order its status by hand.
- **OpenCart 4: "Extension already installed!" on upload.** See Updating below.

## Updating and removing

- **OpenCart 3.** Upload the new `hesabe.ocmod.zip` in **Extensions → Installer**. The
  settings stay.
- **OpenCart 4.** OpenCart 4 does not install over an installed extension. Note your four
  keys, then: **Extensions → Extensions → Payments**, uninstall **Hesabe**; **Extensions →
  Installer**, uninstall **Hesabe** and delete it; upload and install the new package as
  in step 2, and enter the settings again.
- **From 2.1.0 to 2.1.1.** Nothing to do after the update. Deema is no longer listed for
  an order under 10.000 KWD, and on an account that has payment type `13` the **Apple
  Pay** entry opens it. On OpenCart 4 the settings are entered again, as for every
  update.
- **From 2.0.0 to 2.1.0.** Version 2.1.0 lists Apple Pay as two entries and adds Deema.
  On OpenCart 3 the settings stay as they were, with the two new methods not ticked: open
  the Hesabe settings, tick **Apple Pay (KNET)** and **Deema** if you want them, and
  save. That save also adds their rows to the list of payment extensions. An account
  that has Apple Pay through KNET alone had it listed as **Apple Pay** in 2.0.0; it is
  **Apple Pay (KNET)** now. On OpenCart 4 the settings are entered again, and every
  method starts ticked.
- **Coming from the packages of 2020 (OpenCart 3).** The earlier **Hesabe KNET** and
  **Hesabe MPGS** extensions and this one are separate extensions with separate settings,
  and they can be installed side by side. Install this one, enter the keys, make a test
  payment, then uninstall the two earlier ones under **Extensions → Extensions →
  Payments** and delete their uploads under **Extensions → Installer**.
- **Removing.** Uninstalling the extension removes its settings. The `hesabe_checkout`
  table is left in place on purpose: a payment that is still on its way can only be
  matched to its order through it.

## Development

```bash
php tests/run.php            # the tests of core/, no framework needed
php tools/build.php          # builds the two hesabe.ocmod.zip packages
php tools/build.php --check  # fails when a committed package differs from the source
```

Each package is its `src/` folder plus `core/`, copied in as `system/library/hesabe/`.
Change the source, run the build, and commit the source and the packages together. CI
(`.github/workflows/ci.yml`) lints every PHP file and runs the tests on PHP 7.4 to 8.5,
and fails when a package was not rebuilt.
