<!--
Purpose: Documents Team 1's Master Data implementation and setup.
@author    Pinaki Das <pinaki.das@sage.com>
@copyright 2026 Sage Intacct Corporation, All Rights Reserved
-->

# Team 1 — Master Data

## Current progress

Open **Master Data** after signing in. The Vendors and GL Accounts tabs support search, field filters, sorting, grouping, pagination, and manual refresh.

| Area | Implemented behavior |
| --- | --- |
| Vendor list and details | The list combines Sage Intacct vendors with Oracle vendors that have no matching Intacct row. A verified REST key takes precedence when linking records. The list can also link a unique match by vendor code. If the Intacct vendor query fails, the list shows Oracle records and a warning. Vendor details are available in a dialog and on a dedicated page. |
| Vendor creation | **Create Vendor** saves the vendor to Oracle. The form currently uses a fixed payment-term dropdown. Oracle stores the selected identifier with its original capitalization and spaces. |
| Vendor synchronization | **Sync** is available for eligible Oracle vendors. It links an existing Intacct vendor or creates one and saves the Intacct REST key in `VENDORS.INTACCT_VENDOR_ID`. The latest synchronization outcome is visible in the vendor's comments. |
| GL accounts | The list and detail view read from Sage Intacct. Users can search by account ID or name and filter by status. |
| Payment-term lookup | The API can query active Sage Intacct AP terms and returns each configured term name as both `id` and `name`. Connecting this endpoint to the Create Vendor dropdown remains open. |

## Local setup

1. Follow the [project setup](../../README.md#local-setup) for Oracle and PHP OCI8. Review and apply the pending migrations with `./migration.sh --plan` and `./migration.sh` from the project root. The [Master Data migrations](../../database/012-master-data-add-comments) add `VENDORS.COMMENTS`, remove the fixed payment-term and status constraints, and convert existing `ON_HOLD` vendors to `ACTIVE_NON_POSTING`.
2. Configure the project's local `.env` using [.env.example](../../.env.example). Vendor and GL integration requires `INTACCT_BASE_URL`, the full `INTACCT_USERNAME` for the target company and entity, `INTACCT_CLIENT_ID`, `INTACCT_CLIENT_SECRET`, and `INTACCT_COOKIE_KEY`. The default `INTACCT_GRANT_TYPE` is `password`, which requires `INTACCT_PASSWORD` and accepts an optional `INTACCT_TOKEN_SCOPE`. The integration also supports `client_credentials`.
3. Enable cURL and OpenSSL in the PHP runtime serving the app. Open the app over HTTPS and sign in to exercise the Intacct vendor and GL flows.
4. To use the payment-terms API, also set `INTELLIFLOW_INTACCT_CLIENT_ID`, `INTELLIFLOW_INTACCT_CLIENT_SECRET`, and `INTELLIFLOW_INTACCT_USERNAME`. This endpoint uses the client credentials grant against `https://api.intacct.com/ia/api/v1`.

### Sage Intacct cookie key

Run the following command in a terminal with OpenSSL installed to generate a Base64-encoded 32-byte key.

```sh
openssl rand -base64 32
```

Paste the full output after `INTACCT_COOKIE_KEY=` in the project root's local `.env`, including any trailing `=` padding. The server uses the key to encrypt the Sage Intacct token cookie. Keep it private and out of version control.

## API routes and permissions

Paths are relative to `/api/index.php` under the app's base URL. All routes require an authenticated app session.

| Method and route | Required permission | Behavior |
| --- | --- | --- |
| `GET /master_data/vendors` | `vendors.read` | Lists merged vendors and accepts `search`, `status`, and `refresh=1`. |
| `GET /master_data/vendors/{vendorId}` | `vendors.read` | Uses an Oracle vendor ID by default. Pass `source=intacct` with an Intacct REST key. |
| `POST /master_data/vendors` | `vendors.create` and CSRF token | Creates an Oracle vendor. |
| `POST /master_data/vendors/{vendorId}/sync` | `vendors.read`, `vendors.create`, and CSRF token | Synchronizes the Oracle vendor with Intacct. |
| `GET /master_data/vendors/payment_terms` | `vendors.create` | Lists active Intacct AP payment terms. |
| `GET /master_data/gl_accounts` | `gl_accounts.read` | Lists Intacct GL accounts and accepts `search`, `active=Y`, `active=N`, `accountType`, `normalBalance`, `closingType`, and `refresh=1`. |
| `GET /master_data/gl_accounts/{glAccountId}` | `gl_accounts.read` | Fetches an Intacct GL account by REST key. |

Send the session's CSRF token in the `X-CSRF-Token` header for POST requests. Vendor status filters accept `ACTIVE`, `ACTIVE_NON_POSTING`, and `INACTIVE`. See the [Master Data OpenAPI schema](../../openapi/master_data/master-data.yaml) for request and response details.

## Implementation

- [APIHandler.php](api/APIHandler.php) dispatches Master Data routes and checks permissions and CSRF tokens. The browser uses the [shared Smarty helpers](../common/view/web.php) and [Master Data templates](../views/master_data).
- [MasterDataService.php](services/MasterDataService.php) handles Oracle reads, vendor creation, and synchronization writes. SQL values use named binds through the [shared Oracle database wrapper](../common/db/class.db.php).
- [IntacctMasterDataService.php](services/IntacctMasterDataService.php) merges vendor records and coordinates synchronization. The [vendor converter](services/conversion.php) sends the vendor code, name, currency, payment term, and optional email and phone when creating a vendor in Intacct. The service records a pending attempt in Oracle before sending the request. If the result is ambiguous and the vendor cannot be found in Intacct, it records that reconciliation is required and blocks another create attempt.
- [IntacctClient.php](api/IntacctClient.php) handles paginated Intacct queries. [IntacctTokenManager.php](api/IntacctTokenManager.php) manages OAuth tokens and the encrypted cookie. The [query cache](api/IntacctQueryCache.php) stores vendor and GL list results for up to five minutes under `storage/cache/master-data/`. **Refresh** bypasses the cache. Successful vendor synchronization invalidates the vendor query cache.

## Sandbox verification

1. Open **Vendors** and **GL Accounts** over HTTPS and check that lists and details load. Use **Refresh** to check that each list can fetch fresh results.
2. Create a vendor in Oracle with a unique code and a payment term available in the target Intacct company. Click **Sync**, check that the vendor appears as an Intacct record, and verify the saved key and outcome in Oracle.
3. Call the payment-terms endpoint with a user who has `vendors.create` and confirm that it returns active terms for the configured company.
