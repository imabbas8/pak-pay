# PakPay HTTP route reference

PakPay is a Laravel package, not a hosted API. These files describe the
HTTP routes that exist inside the merchant's own Laravel app, so gateway
callbacks and the hosted checkout redirect can be inspected in API tools.

- [`openapi.yaml`](openapi.yaml): OpenAPI 3.0 description of
  `GET /pakpay/redirect/{token}`, the per-gateway callback routes
  registered with `PakPay::callbackRoute()` (JazzCash, EasyPaisa, Safepay,
  NayaPay, PayFast), and the payment link flow.
- [`postman/PakPay.postman_collection.json`](postman/PakPay.postman_collection.json):
  the same requests as a Postman collection. Import it, then set the
  `base_url` collection variable to your own app URL.

Payment links have no HTTP endpoint in the package. Server side,
`PakPay::paymentLink($request)` returns `url`, `transaction_id`, `gateway`
and `order_id`. The customer opens that `url` with a GET request, and the
gateway calls the matching callback route when the payment finishes.

All example values are demo values. Signature fields are placeholders and
will not verify. Never put real merchant keys, salts, passwords or
customer data in these files, in Postman, or in an issue.
