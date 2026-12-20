# API reference (v1)

Generated from `php artisan route:list --path=api` on 2026-12-09 (165 endpoints). Regenerate after changing routes.

## Conventions

- Base URL: `https://www.boqsplatform.com/api/v1`. Send `Accept: application/json`.
- Authentication: `POST /api/v1/auth/login` returns a token; send it as `Authorization: Bearer <token>` (Laravel Sanctum).
- Responses: `{ "success": true, "data": ... }`; errors return `success: false` with `message` (and `errors` for validation, status 422).
- Access: "permission" and "role" are checked per request; "plan feature" needs an active subscription or top-up with that feature.
- Prices: `change` and `change_percent` are `null` when there is no earlier price (never a fake 0). Approved BOQ items cannot be re-priced (422).
- Comparison (`POST /hardware-prices/compare`): only offers with the same unit type, currency and tax basis are ranked; `comparable`, `comparison_note`, `unit_price` and `base_unit` explain the basis.

## admin

| Method | Path | Auth | Requirements | Handler |
|---|---|---|---|---|
| GET | `/api/v1/admin/faqs` | token | role super-admin | FaqController@index |
| POST | `/api/v1/admin/faqs` | token | role super-admin, rate limit 10,1 | FaqController@store |
| PUT | `/api/v1/admin/faqs/{faq}` | token | role super-admin, rate limit 10,1 | FaqController@update |

## ai-providers

| Method | Path | Auth | Requirements | Handler |
|---|---|---|---|---|
| GET | `/api/v1/ai-providers` | token | permission hardware-prices.view | AiProviderController@index |
| POST | `/api/v1/ai-providers` | token | permission hardware-prices.manage, rate limit 10,1 | AiProviderController@store |
| DELETE | `/api/v1/ai-providers/{provider}` | token | permission hardware-prices.manage, rate limit 10,1 | AiProviderController@destroy |
| GET | `/api/v1/ai-providers/{provider}` | token | permission hardware-prices.view | AiProviderController@show |
| PUT | `/api/v1/ai-providers/{provider}` | token | permission hardware-prices.manage, rate limit 10,1 | AiProviderController@update |
| POST | `/api/v1/ai-providers/{provider}/set-default` | token | permission hardware-prices.manage, rate limit 10,1 | AiProviderController@setDefault |
| POST | `/api/v1/ai-providers/{provider}/test` | token | permission hardware-prices.manage, rate limit 30,1 | AiProviderController@test |

## auth

| Method | Path | Auth | Requirements | Handler |
|---|---|---|---|---|
| DELETE | `/api/v1/auth/avatar` | token |  | AuthController@deleteAvatar |
| POST | `/api/v1/auth/avatar` | token | rate limit 20,1 | AuthController@updateAvatar |
| POST | `/api/v1/auth/forgot-password` | public | rate limit 5,1 | AuthController@forgotPassword |
| POST | `/api/v1/auth/login` | public | rate limit 5,1 | AuthController@login |
| POST | `/api/v1/auth/logout` | token |  | AuthController@logout |
| GET | `/api/v1/auth/me` | token |  | AuthController@me |
| PUT | `/api/v1/auth/profile` | token |  | AuthController@updateProfile |
| POST | `/api/v1/auth/register` | public | rate limit 5,1 | AuthController@register |

## boq-items

| Method | Path | Auth | Requirements | Handler |
|---|---|---|---|---|
| GET | `/api/v1/boq-items/{boqItem}` | token | permission boq.view, plan feature boq.management | BoqController@item |
| POST | `/api/v1/boq-items/{boqItem}/apply-price` | token | permission hardware-prices.view | HardwarePriceController@applyPrice |
| GET | `/api/v1/boq-items/{boqItem}/matches` | token | permission hardware-prices.view | HardwarePriceController@matchBoqItem |
| POST | `/api/v1/boq-items/{boqItem}/price` | token | permission boq.edit, plan feature boq.management, rate limit 30,1 | BoqController@price |
| GET | `/api/v1/boq-items/{boqItem}/price-history` | token | permission boq.view, plan feature boq.management | BoqController@priceHistory |
| GET | `/api/v1/boq-items/{boqItem}/rate-suggestions` | token | permission rates.view | RateController@suggestions |

## boqs

| Method | Path | Auth | Requirements | Handler |
|---|---|---|---|---|
| GET | `/api/v1/boqs` | token | permission boq.view, plan feature boq.management | BoqController@index |
| POST | `/api/v1/boqs` | token | permission boq.edit, plan feature boq.management, rate limit 10,1 | BoqController@store |
| DELETE | `/api/v1/boqs/{boq}` | token | permission boq.edit, plan feature boq.management, rate limit 10,1 | BoqController@destroy |
| GET | `/api/v1/boqs/{boq}` | token | permission boq.view, plan feature boq.management | BoqController@show |
| PATCH | `/api/v1/boqs/{boq}` | token | permission boq.edit, plan feature boq.management, rate limit 30,1 | BoqController@update |
| POST | `/api/v1/boqs/{boq}/estimates` | token | permission boq.edit, plan feature boq.management, rate limit 10,1 | BoqController@uploadEstimates |
| GET | `/api/v1/boqs/{boq}/estimates/template` | token | permission boq.view, plan feature boq.management | BoqController@estimatesTemplate |
| GET | `/api/v1/boqs/{boq}/items` | token | permission boq.view, plan feature boq.management | BoqController@items |
| POST | `/api/v1/boqs/{boq}/items/bulk-review` | token | permission boq.edit, plan feature boq.management, rate limit 30,1 | BoqController@bulkReview |
| GET | `/api/v1/boqs/{boq}/locations` | token | permission boq.view, plan feature boq.management | BoqController@locations |
| GET | `/api/v1/boqs/{boq}/locations/compare` | token | permission boq.view, plan feature boq.management | BoqController@compareLocations |
| POST | `/api/v1/boqs/{boq}/locations/use` | token | permission boq.edit, plan feature boq.management, rate limit 30,1 | BoqController@useLocation |
| GET | `/api/v1/boqs/{boq}/pdf` | token | permission boq.view, plan feature boq.management, rate limit 10,1 | BoqController@pdf |
| POST | `/api/v1/boqs/{boq}/price-all` | token | permission boq.edit, plan feature boq.management, rate limit 5,1 | BoqController@priceAll |
| GET | `/api/v1/boqs/{boq}/price-check` | token | permission boq.view, plan feature boq.management | PriceInsightsController@boqPriceCheck |
| POST | `/api/v1/boqs/{boq}/pricing-batches` | token | permission boq.edit, plan feature boq.management, rate limit 5,1 | BoqController@startPricingBatch |
| GET | `/api/v1/boqs/{boq}/pricing-history` | token |  | BoqController@pricingHistory |
| GET | `/api/v1/boqs/{boq}/pricing-history/{location}` | token |  | BoqController@pricingHistory |
| POST | `/api/v1/boqs/{boq}/pricing-jobs` | token | permission boq.edit, plan feature boq.management, rate limit 10,1 | BoqPricingJobController@store |
| POST | `/api/v1/boqs/{boq}/process` | token | permission boq.edit, plan feature boq.management, plan feature boq.import.excel,boq_imports, rate limit 5,1 | BoqController@process |
| POST | `/api/v1/boqs/{boq}/share/email` | token | permission boq.view, plan feature boq.management, rate limit 10,1 | BoqController@shareEmail |
| GET | `/api/v1/boqs/{boq}/share/link` | token | permission boq.view, plan feature boq.management, rate limit 30,1 | BoqController@shareLink |
| GET | `/api/v1/boqs/{boq}/signatures` | token | plan feature boq.management | BoqSignatureController@index |
| POST | `/api/v1/boqs/{boq}/signatures` | token | plan feature boq.management, rate limit 20,1 | BoqSignatureController@store |
| DELETE | `/api/v1/boqs/{boq}/signatures/client-request` | token | plan feature boq.management | BoqSignatureController@cancelClientRequest |
| POST | `/api/v1/boqs/{boq}/signatures/client-request` | token | plan feature boq.management, rate limit 10,1 | BoqSignatureController@requestClient |
| DELETE | `/api/v1/boqs/{boq}/signatures/{role}` | token | plan feature boq.management | BoqSignatureController@destroy |
| GET | `/api/v1/boqs/{boq}/signed-documents` | token | plan feature boq.management | BoqSignedDocumentController@index |
| POST | `/api/v1/boqs/{boq}/signed-documents` | token | plan feature boq.management, rate limit 10,1 | BoqSignedDocumentController@store |
| DELETE | `/api/v1/boqs/{boq}/signed-documents/{document}` | token | plan feature boq.management | BoqSignedDocumentController@destroy |
| GET | `/api/v1/boqs/{boq}/signed-documents/{document}/download` | token | plan feature boq.management, rate limit 30,1 | BoqSignedDocumentController@download |

## categories

| Method | Path | Auth | Requirements | Handler |
|---|---|---|---|---|
| GET | `/api/v1/categories` | token |  | CategoryController@index |

## company-profile

| Method | Path | Auth | Requirements | Handler |
|---|---|---|---|---|
| GET | `/api/v1/company-profile` | token |  | CompanyProfileController@show |
| POST | `/api/v1/company-profile` | token | rate limit 20,1 | CompanyProfileController@update |

## dashboard

| Method | Path | Auth | Requirements | Handler |
|---|---|---|---|---|
| GET | `/api/v1/dashboard` | token |  | DashboardController@index |

## expense-receipts

| Method | Path | Auth | Requirements | Handler |
|---|---|---|---|---|
| GET | `/api/v1/expense-receipts/{receipt}/download` | token | rate limit 30,1 | ExpenseReceiptController@download |

## expenses

| Method | Path | Auth | Requirements | Handler |
|---|---|---|---|---|
| GET | `/api/v1/expenses` | token |  | ExpenseController@index |
| POST | `/api/v1/expenses` | token | rate limit 10,1 | ExpenseController@store |
| POST | `/api/v1/expenses/extract` | token | rate limit 10,1 | ExpenseController@extract |
| GET | `/api/v1/expenses/projects` | token | rate limit 60,1 | ExpenseController@projects |
| GET | `/api/v1/expenses/{expense}` | token |  | ExpenseController@show |
| PUT | `/api/v1/expenses/{expense}` | token | rate limit 10,1 | ExpenseController@update |
| POST | `/api/v1/expenses/{expense}/receipts` | token | rate limit 10,1 | ExpenseReceiptController@store |

`POST /api/v1/expenses` accepts an optional `client_reference` (letters, digits, `-`, `_`; up to 64). The mobile app sets it on expenses recorded offline. If the same person sends an identical expense again with a reference (for example after the first response was lost), the saved expense is returned with status 200 instead of a 409 duplicate error. Without a reference, or from another person, an identical expense is still refused with 409.

## follow-ups and site notes (mobile)

| Method | Path | Auth | Requirements | Handler |
|---|---|---|---|---|
| GET | `/api/v1/follow-ups` | token | rate limit 120,1 (field-read) | FieldController@followUps |
| POST | `/api/v1/follow-ups/{followUp}/status` | token | rate limit 60,1 (field-write) | FieldController@followUpStatus |
| GET | `/api/v1/projects/{project}/follow-up-options` | token | rate limit 120,1 (field-read) | FieldController@followUpOptions |
| POST | `/api/v1/projects/{project}/follow-ups` | token | rate limit 60,1 (field-write) | FieldController@storeFollowUp |
| GET | `/api/v1/projects/{project}/notes` | token | rate limit 120,1 (field-read) | FieldController@notes |
| POST | `/api/v1/projects/{project}/notes` | token | rate limit 60,1 (field-write) | FieldController@storeNote |
| POST | `/api/v1/notes/{comment}/photos` | token | rate limit 60,1 (field-write) | FieldController@storeNotePhoto |
| GET | `/api/v1/note-photos/{photo}` | token | rate limit 120,1 (field-read) | FieldController@notePhoto |

- `GET follow-ups` lists my open follow-ups across projects; with `?project_id=` it lists every follow-up of that project (open first).
- Site notes are project comments: they appear under Comments on the project page, and `@Full Name` mentions notify people, as on the web. Photos are JPG, PNG or WebP, up to 20 MB and 10 per note; only the note's author adds them, and sending the same photo again returns the stored one.
- Creating a follow-up or note accepts `client_reference` (letters, digits, `-`, `_`; up to 64). Sending the same reference again returns the saved record with 200 instead of creating a second one. Setting a follow-up's status to the one it already has changes nothing.
- These routes have their own rate-limit buckets, so a phone sending a queue of offline notes is not blocked by other requests.

## faqs

| Method | Path | Auth | Requirements | Handler |
|---|---|---|---|---|
| GET | `/api/v1/faqs` | token | rate limit 60,1 | PublishedFaqController@index |

## hardware-categories

| Method | Path | Auth | Requirements | Handler |
|---|---|---|---|---|
| GET | `/api/v1/hardware-categories` | token | permission hardware-prices.view | HardwareCategoryController@index |
| POST | `/api/v1/hardware-categories` | token | permission hardware-prices.manage, rate limit 10,1 | HardwareCategoryController@store |
| DELETE | `/api/v1/hardware-categories/{category}` | token | permission hardware-prices.manage, rate limit 10,1 | HardwareCategoryController@destroy |
| GET | `/api/v1/hardware-categories/{category}` | token | permission hardware-prices.view | HardwareCategoryController@show |
| PUT | `/api/v1/hardware-categories/{category}` | token | permission hardware-prices.manage, rate limit 10,1 | HardwareCategoryController@update |
| POST | `/api/v1/hardware-categories/{category}/toggle-active` | token | permission hardware-prices.manage, rate limit 10,1 | HardwareCategoryController@toggleActive |

## hardware-prices

| Method | Path | Auth | Requirements | Handler |
|---|---|---|---|---|
| GET | `/api/v1/hardware-prices` | token | permission hardware-prices.view | HardwarePriceController@index |
| GET | `/api/v1/hardware-prices/categories` | token |  | HardwarePriceController@categories |
| GET | `/api/v1/hardware-prices/changes` | token | permission hardware-prices.view | PriceInsightsController@changes |
| POST | `/api/v1/hardware-prices/compare` | token | permission hardware-prices.view | HardwarePriceController@compare |
| POST | `/api/v1/hardware-prices/fetch` | token | permission hardware-prices.manage, rate limit 5,1 | HardwarePriceController@fetchNow |
| GET | `/api/v1/hardware-prices/fetch-status` | token | permission hardware-prices.manage | HardwarePriceController@fetchStatus |
| GET | `/api/v1/hardware-prices/filters` | token | permission hardware-prices.view | HardwarePriceController@filters |
| GET | `/api/v1/hardware-prices/recommendations` | token | permission hardware-prices.view | HardwarePriceController@recommendations |
| GET | `/api/v1/hardware-prices/statistics` | token | permission hardware-prices.view | HardwarePriceController@statistics |
| GET | `/api/v1/hardware-prices/{hardwarePrice}` | token | permission hardware-prices.view | HardwarePriceController@show |
| GET | `/api/v1/hardware-prices/{hardwarePrice}/history` | token | permission hardware-prices.view | HardwarePriceController@history |
| GET | `/api/v1/hardware-prices/{hardwarePrice}/monthly` | token | permission hardware-prices.view | PriceInsightsController@monthly |

## invitations

| Method | Path | Auth | Requirements | Handler |
|---|---|---|---|---|
| GET | `/api/v1/invitations` | token |  | InvitationController@index |
| POST | `/api/v1/invitations` | token | rate limit 10,1 | InvitationController@store |
| POST | `/api/v1/invitations/accept` | token | rate limit 5,1 | InvitationController@accept |
| GET | `/api/v1/invitations/roles` | token | rate limit 60,1 | InvitationController@roles |
| DELETE | `/api/v1/invitations/{invitation}` | token | rate limit 10,1 | InvitationController@destroy |
| GET | `/api/v1/invitations/{invitation}` | token |  | InvitationController@show |
| PUT | `/api/v1/invitations/{invitation}` | token | rate limit 10,1 | InvitationController@update |

## mcp

| Method | Path | Auth | Requirements | Handler |
|---|---|---|---|---|
| POST | `/api/v1/mcp/tools/{tool}` | token | rate limit 60,1 | Mcp\McpToolController |

## mobile-config

| Method | Path | Auth | Requirements | Handler |
|---|---|---|---|---|
| GET | `/api/v1/mobile-config` | public | rate limit 60,1 | MobileConfigController |

## notifications

| Method | Path | Auth | Requirements | Handler |
|---|---|---|---|---|
| GET | `/api/v1/notifications` | token |  | NotificationController@index |
| POST | `/api/v1/notifications/{notification}/read` | token |  | NotificationController@markAsRead |

## payment-gateways

| Method | Path | Auth | Requirements | Handler |
|---|---|---|---|---|
| GET | `/api/v1/payment-gateways` | token |  | PaymentController@gateways |

## payment-webhooks

| Method | Path | Auth | Requirements | Handler |
|---|---|---|---|---|
| POST | `/api/v1/payment-webhooks/{gatewayCode}` | public | rate limit 120,1 | PaymentController@webhook |

## plans

| Method | Path | Auth | Requirements | Handler |
|---|---|---|---|---|
| GET | `/api/v1/plans` | public | rate limit 60,1 | PlanController@index |
| GET | `/api/v1/plans/{plan}` | token |  | PlanController@show |

## pricing-batches

| Method | Path | Auth | Requirements | Handler |
|---|---|---|---|---|
| GET | `/api/v1/pricing-batches/{batch}` | token |  | BoqController@pricingBatch |

## pricing-jobs

| Method | Path | Auth | Requirements | Handler |
|---|---|---|---|---|
| GET | `/api/v1/pricing-jobs/{job}` | token | permission boq.view, plan feature boq.management | BoqPricingJobController@show |
| POST | `/api/v1/pricing-jobs/{job}/cancel` | token | permission boq.edit, plan feature boq.management | BoqPricingJobController@cancel |
| POST | `/api/v1/pricing-jobs/{job}/lock` | token | permission boq.edit, plan feature boq.management | BoqPricingJobController@lock |
| POST | `/api/v1/pricing-jobs/{job}/next-batch` | token | permission boq.edit, plan feature boq.management | BoqPricingJobController@nextBatch |
| POST | `/api/v1/pricing-jobs/{job}/pause` | token | permission boq.edit, plan feature boq.management | BoqPricingJobController@pause |
| GET | `/api/v1/pricing-jobs/{job}/progress` | token | permission boq.view, plan feature boq.management | BoqPricingJobController@progress |
| POST | `/api/v1/pricing-jobs/{job}/resume` | token | permission boq.edit, plan feature boq.management | BoqPricingJobController@resume |
| POST | `/api/v1/pricing-jobs/{job}/retry-failed` | token | permission boq.edit, plan feature boq.management | BoqPricingJobController@retryFailed |
| POST | `/api/v1/pricing-jobs/{job}/start` | token | permission boq.edit, plan feature boq.management | BoqPricingJobController@start |
| POST | `/api/v1/pricing-jobs/{job}/unlock` | token | permission boq.edit, plan feature boq.management | BoqPricingJobController@unlock |

## project-assignments

| Method | Path | Auth | Requirements | Handler |
|---|---|---|---|---|
| GET | `/api/v1/project-assignments` | token |  | ProjectAssignmentController@index |
| POST | `/api/v1/project-assignments` | token | rate limit 10,1 | ProjectAssignmentController@store |
| GET | `/api/v1/project-assignments/options` | token |  | ProjectAssignmentController@options |
| DELETE | `/api/v1/project-assignments/{assignment}` | token | rate limit 10,1 | ProjectAssignmentController@destroy |

## projects

| Method | Path | Auth | Requirements | Handler |
|---|---|---|---|---|
| GET | `/api/v1/projects` | token | permission projects.view | ProjectController@index |
| POST | `/api/v1/projects` | token | permission projects.create | ProjectController@store |
| DELETE | `/api/v1/projects/{project}` | token | permission projects.edit | ProjectController@destroy |
| GET | `/api/v1/projects/{project}` | token | permission projects.view | ProjectController@show |
| PUT | `/api/v1/projects/{project}` | token | permission projects.edit | ProjectController@update |

## quotations

| Method | Path | Auth | Requirements | Handler |
|---|---|---|---|---|
| GET | `/api/v1/quotations` | token | permission quotations.view | QuotationController@index |
| POST | `/api/v1/quotations` | token | permission quotations.manage, rate limit 10,1 | QuotationController@store |
| GET | `/api/v1/quotations/{quotation}` | token | permission quotations.view | QuotationController@show |
| PUT | `/api/v1/quotations/{quotation}` | token | permission quotations.manage, rate limit 10,1 | QuotationController@store |
| POST | `/api/v1/quotations/{quotation}/accept` | token | permission quotations.manage | QuotationController@accept |
| POST | `/api/v1/quotations/{quotation}/items/{item}/approve` | token | permission quotations.manage | QuotationController@approveLine |
| POST | `/api/v1/quotations/{quotation}/reject` | token | permission quotations.manage | QuotationController@reject |
| POST | `/api/v1/quotations/{quotation}/review` | token | permission quotations.manage | QuotationController@review |

## rates

| Method | Path | Auth | Requirements | Handler |
|---|---|---|---|---|
| GET | `/api/v1/rates` | token | permission rates.view | RateController@index |
| POST | `/api/v1/rates` | token | permission rates.manage, rate limit 10,1 | RateController@store |
| GET | `/api/v1/rates/{rate}` | token | permission rates.view | RateController@show |
| PUT | `/api/v1/rates/{rate}` | token | permission rates.manage, rate limit 10,1 | RateController@update |
| POST | `/api/v1/rates/{rate}/approve` | token | permission rates.manage | RateController@approve |
| POST | `/api/v1/rates/{rate}/reject` | token | permission rates.manage | RateController@reject |

## subscriptions

| Method | Path | Auth | Requirements | Handler |
|---|---|---|---|---|
| GET | `/api/v1/subscriptions` | token |  | SubscriptionController@index |
| POST | `/api/v1/subscriptions` | token |  | SubscriptionController@store |
| GET | `/api/v1/subscriptions/current` | token |  | SubscriptionController@current |
| GET | `/api/v1/subscriptions/proxy` | token | permission subscriptions.view | ProxySubscriptionController@index |
| POST | `/api/v1/subscriptions/proxy` | token | permission subscriptions.manage, rate limit 10,1 | ProxySubscriptionController@store |
| GET | `/api/v1/subscriptions/proxy/beneficiaries` | token | permission subscriptions.view, rate limit 30,1 | ProxySubscriptionController@searchBeneficiaries |
| GET | `/api/v1/subscriptions/proxy/{subscription}` | token | permission subscriptions.view | ProxySubscriptionController@show |
| POST | `/api/v1/subscriptions/proxy/{subscription}/cancel` | token | permission subscriptions.manage, rate limit 10,1 | ProxySubscriptionController@cancel |
| POST | `/api/v1/subscriptions/proxy/{subscription}/payments` | token | permission subscriptions.manage, rate limit 10,1 | ProxySubscriptionController@initiatePayment |
| GET | `/api/v1/subscriptions/{subscription}` | token |  | SubscriptionController@show |
| POST | `/api/v1/subscriptions/{subscription}/payments` | token | rate limit 10,1 | PaymentController@initiate |

## supplier-ratings

| Method | Path | Auth | Requirements | Handler |
|---|---|---|---|---|
| GET | `/api/v1/supplier-ratings/leaderboard` | token | permission hardware-prices.view | SupplierRatingController@leaderboard |
| GET | `/api/v1/supplier-ratings/mine` | token | permission hardware-prices.view | SupplierRatingController@mine |
| GET | `/api/v1/supplier-ratings/summary` | token | permission hardware-prices.view | SupplierRatingController@summary |
| GET | `/api/v1/supplier-ratings/suppliers` | token | permission hardware-prices.view | SupplierRatingController@suppliers |
| GET | `/api/v1/supplier-ratings/suppliers/{supplier}` | token | permission hardware-prices.view | SupplierRatingController@show |
| POST | `/api/v1/supplier-ratings/suppliers/{supplier}` | token | permission hardware-prices.view, rate limit 30,1 | SupplierRatingController@store |
| PATCH | `/api/v1/supplier-ratings/{rating}/visibility` | token | permission hardware-prices.view | SupplierRatingController@visibility |

## suppliers

| Method | Path | Auth | Requirements | Handler |
|---|---|---|---|---|
| GET | `/api/v1/suppliers` | token | permission suppliers.view | SupplierController@index |
| POST | `/api/v1/suppliers` | token | permission suppliers.manage, rate limit 10,1 | SupplierController@store |
| DELETE | `/api/v1/suppliers/{supplier}` | token | permission suppliers.manage | SupplierController@destroy |
| GET | `/api/v1/suppliers/{supplier}` | token | permission suppliers.view | SupplierController@show |
| PUT | `/api/v1/suppliers/{supplier}` | token | permission suppliers.manage, rate limit 10,1 | SupplierController@update |

## topups

| Method | Path | Auth | Requirements | Handler |
|---|---|---|---|---|
| GET | `/api/v1/topups` | token |  | TopupController@index |
| GET | `/api/v1/topups/{topup}` | token |  | TopupController@show |
| POST | `/api/v1/topups/{topup}/payments` | token | rate limit 10,1 | TopupController@initiate |

## transactions

| Method | Path | Auth | Requirements | Handler |
|---|---|---|---|---|
| POST | `/api/v1/transactions/proxy/{transaction}/verify` | token | permission subscriptions.manage, rate limit 20,1 | ProxySubscriptionController@verifyPayment |
| GET | `/api/v1/transactions/{transaction}` | token |  | PaymentController@show |
| GET | `/api/v1/transactions/{transaction}/receipt` | token |  | PaymentController@receipt |
| POST | `/api/v1/transactions/{transaction}/verify` | token | rate limit 20,1 | PaymentController@verify |

