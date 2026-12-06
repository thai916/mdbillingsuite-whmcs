# Razorpay payload fixtures (coexistence regression)

Representative **hand-built** payloads following the structure documented at https://razorpay.com/docs/webhooks/payment-links/
(notably `payload.payment.entity.invoice_id` is `null` for Payment Link payments) and the `order.paid` event used by the
official `razorpay-whmcs` gateway webhook. They are NOT captured from a real Razorpay account; replacing them with
captured test-mode payloads is part of the pre-production checklist. Placeholders: `{{PLINK}} {{ORDER}} {{PAYMENT}} {{AMOUNT}} {{INVOICE}} {{REFERENCE}}`.