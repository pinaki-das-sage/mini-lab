# Master Data UI-to-Backend Execution Flow

## 1. Overview

This document describes the implemented Team 1 Master Data module in IntelliFlow Hub. It traces Vendor and GL-account operations from the Smarty/HTML UI through `master_data.js`, `/api/index.php`, `MasterDataService`, `OracleDatabase`, Oracle, JSON, and back to the browser.

The source of truth is the repository implementation. This is an execution model, not a proposed architecture.

## 2. Actual MVC Architecture

This application uses a framework-free, hybrid MVC-style structure rather than strict MVC.

- **View:** Smarty templates in `app/views/master_data/master_data.tpl` and `app/views/layout.tpl` render permission-aware HTML. The Master Data page is rendered by `public/master_data/index.php`.
- **Browser-side controller:** `public/assets/master_data/master_data.js` owns event handlers, fetch calls, loading state, filters, pagination, dialog state, validation, and row rendering.
- **Controller/router:** `public/api/index.php` handles HTTP method/path dispatch, session lookup, permission checks, CSRF checks, JSON parsing, service calls, status codes, and JSON responses.
- **Model/business logic:** `app/master_data/services/MasterDataService.php` validates fields, performs uniqueness checks, maps Oracle rows, and builds SQL. `app/common/db/class.db.php` is the database abstraction.
- **Database:** `VENDORS`, `GL_ACCOUNTS`, `VENDORS_SEQ`, and `GL_ACCOUNTS_SEQ` in Oracle.
- **Permission and session plumbing:** `app/common/view/web.php` and `app/common/auth/permissions.php` provide sessions, CSRF, user lookup, and object/action checks.

## 3. File and Class Responsibility Map

| File or symbol | Responsibility |
|---|---|
| `public/master_data/index.php` | Requires an authenticated user and renders `master_data/master_data.tpl` with vendor and GL permissions. |
| `app/views/master_data/master_data.tpl` | Renders tabs, toolbar, tables, create/edit dialogs, details dialog, and permission-controlled controls. |
| `app/views/layout.tpl` | Base HTML, navigation, user menu, layout styles/scripts. |
| `public/assets/master_data/master_data.js` | Browser-side state and all Master Data UI/API behavior. |
| `public/api/index.php` | API routing and HTTP response generation. |
| `app/common/view/web.php` | `intelliFlowStartSession()`, `intelliFlowCurrentUser()`, `intelliFlowValidCsrf()`, Smarty rendering, and service factories. |
| `app/common/auth/permissions.php` | `intelliFlowCan()` and object/action registration. |
| `app/master_data/services/MasterDataService.php` | Master Data validation, SQL, mapping, uniqueness, and soft deactivation. |
| `app/common/db/class.db.php` | OCI8 connection, bind variables, SELECT/execute operations, and transaction/OCI exception handling. |
| `app/bootstrap.php` | Lazy Oracle connection factory `intelliFlowDatabase()`. |
| `openapi/openapi.yaml` | API server and Master Data path composition. |
| `openapi/master_data/master-data.yaml` | Implemented Master Data contracts and response schemas. |

## 4. Master Data Component Diagram

```mermaid
flowchart TD
    U[User] --> V[app/views/master_data/master_data.tpl
Smarty HTML + dialogs]
    V --> JS[public/assets/master_data/master_data.js
Browser controller]
    JS -->|GET or POST JSON| API[public/api/index.php
Route controller]
    API --> SEC[app/common/view/web.php
app/common/auth/permissions.php
Session, CSRF, permissions]
    SEC --> SVC[app/master_data/services/MasterDataService.php
Validation and SQL construction]
    SVC --> DB[app/common/db/class.db.php
OracleDatabase]
    DB --> ORA[(Oracle
VENDORS / GL_ACCOUNTS / sequences)]
    ORA --> DB
    DB --> SVC
    SVC --> API
    API -->|application/json| JS
    JS --> V
```

## 5. Vendor DFA-Style State Diagram

The following is a state-transition model for documentation. It is not claimed to be a mathematically complete deterministic finite automaton.

```mermaid
stateDiagram-v2
    [*] --> Idle

    Idle --> Loading : Tab open / initialization / search / status / refresh / clear
    Loading --> Viewing : GET 200 with data array
    Loading --> Error : GET 4xx / 5xx / invalid response

    Viewing --> Loading : Search submit / status change / refresh / clear / pagination render
    Viewing --> Viewing : Pagination client-side page change
    Viewing --> Creating : Click Create Vendor
    Viewing --> ViewingDetails : Click View
    Viewing --> Editing : Click Edit Vendor
    Viewing --> ConfirmDeactivate : Click Deactivate Vendor

    ViewingDetails --> ViewingDetails : GET 200 / showDetails()
    ViewingDetails --> Idle : Close details dialog
    ViewingDetails --> Error : GET 404 / 403 / 401 / 500

    Creating --> Validating : Submit vendor-form
    Editing --> Validating : Submit vendor-form
    Creating --> Cancelled : Click vendor-cancel / vendor-close / Escape
    Editing --> Cancelled : Click vendor-cancel / vendor-close / Escape

    Validating --> Creating : reportValidity() failed
    Validating --> Editing : reportValidity() failed / no client changes
    Validating --> Submitting : Valid create payload or changed update payload

    Submitting --> Success : POST 201 create / POST 200 update
    Submitting --> Conflict : POST 409
    Submitting --> ValidationError : POST 422 / 400
    Submitting --> Unauthorized : POST 401
    Submitting --> Forbidden : POST 403 permission or CSRF
    Submitting --> Error : POST 500 / network / invalid JSON

    Conflict --> Creating : Edit create form
    Conflict --> Editing : Edit update form
    ValidationError --> Creating : Edit create form
    ValidationError --> Editing : Edit update form
    Unauthorized --> Error : Show session-expired message
    Forbidden --> Creating : Edit create form
    Forbidden --> Editing : Edit update form

    Success --> Loading : Close dialog / refresh or loadVendors()
    Error --> Creating : Create form remains open
    Error --> Editing : Edit form remains open

    ConfirmDeactivate --> Viewing : Confirm cancelled
    ConfirmDeactivate --> Submitting : Confirm accepted
    Submitting --> Viewing : POST 200 / loadVendors()

    Cancelled --> Viewing : dialog.close()
```

## 6. GL Account DFA-Style State Diagram

```mermaid
stateDiagram-v2
    [*] --> Idle

    Idle --> Loading : First GL tab open / initialization / search / active filter / refresh / clear
    Loading --> Viewing : GET 200 with data array
    Loading --> Error : GET 4xx / 5xx / invalid response

    Viewing --> Loading : Search submit / active change / refresh / clear / pagination render
    Viewing --> Viewing : Pagination client-side page change
    Viewing --> Creating : Click Create GL Account
    Viewing --> ViewingDetails : Click View
    Viewing --> Editing : Click Edit GL Account
    Viewing --> ConfirmDeactivate : Click Deactivate GL Account

    ViewingDetails --> ViewingDetails : GET 200 / showDetails()
    ViewingDetails --> Idle : Close details dialog
    ViewingDetails --> Error : GET 404 / 403 / 401 / 500

    Creating --> Validating : Submit gl-form
    Editing --> Validating : Submit gl-form
    Creating --> Cancelled : Click gl-cancel / gl-close / Escape
    Editing --> Cancelled : Click gl-cancel / gl-close / Escape

    Validating --> Creating : reportValidity() failed
    Validating --> Editing : reportValidity() failed / no client changes
    Validating --> Submitting : Valid create payload or changed update payload

    Submitting --> Success : POST 201 create / POST 200 update
    Submitting --> Conflict : POST 409
    Submitting --> ValidationError : POST 422 / 400
    Submitting --> Unauthorized : POST 401
    Submitting --> Forbidden : POST 403 permission or CSRF
    Submitting --> Error : POST 500 / network / invalid JSON

    Success --> Loading : Close dialog / refresh or loadGL()
    Conflict --> Creating : Edit create form
    Conflict --> Editing : Edit update form
    ValidationError --> Creating : Edit create form
    ValidationError --> Editing : Edit update form
    Forbidden --> Creating : Edit create form
    Forbidden --> Editing : Edit update form

    ConfirmDeactivate --> Viewing : Confirm cancelled
    ConfirmDeactivate --> Submitting : Confirm accepted
    Submitting --> Viewing : POST 200 / loadGL()

    Cancelled --> Viewing : dialog.close()
```

## 7. Modal Lifecycle State Diagram

```mermaid
stateDiagram-v2
    [*] --> Closed

    Closed --> VendorCreating : openVendor(null)
    Closed --> VendorEditing : openVendor(await getVendor(id))
    Closed --> GLCreating : openGL(null)
    Closed --> GLEditing : openGL(await getGL(id))

    VendorCreating --> VendorValidating : vendor-form submit
    VendorEditing --> VendorValidating : vendor-form submit
    GLCreating --> GLValidating : gl-form submit
    GLEditing --> GLValidating : gl-form submit

    VendorValidating --> VendorCreating : Browser validation failed
    VendorValidating --> VendorEditing : Browser validation failed
    VendorValidating --> VendorSubmitting : Valid payload / changed fields
    GLValidating --> GLCreating : Browser validation failed
    GLValidating --> GLEditing : Browser validation failed
    GLValidating --> GLSubmitting : Valid payload / changed fields

    VendorSubmitting --> Closed : POST success / dialog.close()
    GLSubmitting --> Closed : POST success / dialog.close()
    VendorSubmitting --> VendorSubmittingError : POST/transport error
    GLSubmitting --> GLSubmittingError : POST/transport error

    VendorSubmittingError --> VendorCreating : Create form remains open
    VendorSubmittingError --> VendorEditing : Edit form remains open
    GLSubmittingError --> GLCreating : Create form remains open
    GLSubmittingError --> GLEditing : Edit form remains open

    VendorCreating --> Closed : vendor-cancel / vendor-close / Escape
    VendorEditing --> Closed : vendor-cancel / vendor-close / Escape
    GLCreating --> Closed : gl-cancel / gl-close / Escape
    GLEditing --> Closed : gl-cancel / gl-close / Escape

    VendorCreating --> Closed : No POST and no changes
    Closed --> DetailsOpen : showDetails(title, entries)
    DetailsOpen --> Closed : record-dialog-close
```

## 8. API Request Lifecycle State Diagram

```mermaid
stateDiagram-v2
    [*] --> ReceiveRequest
    ReceiveRequest --> SessionLookup : intelliFlowStartSession()
    SessionLookup --> Unauthenticated : intelliFlowCurrentUser() == null
    SessionLookup --> AuthorizedSession : Active session user returned

    AuthorizedSession --> RouteMatch : Inspect REQUEST_METHOD + PATH_INFO
    RouteMatch --> ObjectPermission : Vendor or GL Master Data route
    RouteMatch --> MethodNotAllowed : Matching Master Data path with unsupported method
    RouteMatch --> NotFound : Unknown route

    ObjectPermission --> Forbidden : intelliFlowCan() false
    ObjectPermission --> CSRFCheck : Operation is POST
    ObjectPermission --> RequestValidation : Operation is GET

    CSRFCheck --> Forbidden : intelliFlowValidCsrf() false
    CSRFCheck --> DeactivationExtraCheck : Vendor/GL update sets INACTIVE/N
    CSRFCheck --> RequestValidation : Create, ordinary update, deactivate

    DeactivationExtraCheck --> Forbidden : Delete permission false
    DeactivationExtraCheck --> RequestValidation : Delete permission true

    RequestValidation --> Malformed : Invalid JSON / JSON is not object
    RequestValidation --> ValidationError : Search/status/active or field validation failed
    RequestValidation --> ServiceCall : Valid request

    ServiceCall --> Conflict : Duplicate business identifier
    ServiceCall --> NotFound : Entity ID absent
    ServiceCall --> ServerError : Throwable / OCI failure
    ServiceCall --> Success : Service result

    Success --> JSON200 : GET or update/deactivate
    Success --> JSON201 : create
    Success --> JSON403 : Read excluded by response policy

    JSON200 --> [*]
    JSON201 --> [*]
    JSON403 --> [*]
    Unauthenticated --> [*]
    Forbidden --> [*]
    MethodNotAllowed --> [*]
    NotFound --> [*]
    Malformed --> [*]
    ValidationError --> [*]
    Conflict --> [*]
    ServerError --> [*]
```

## 9. Authentication and Authorization Diagram

```mermaid
stateDiagram-v2
    [*] --> SessionStarted : intelliFlowStartSession()
    SessionStarted --> NoSession : No user_id
    SessionStarted --> LoadUser : user_id present
    LoadUser --> InactiveOrMissing : User missing or active false
    LoadUser --> Authenticated : intelliFlowUserService()->getUser()

    NoSession --> HTTP401 : Sign in first
    InactiveOrMissing --> HTTP401 : Session removed

    Authenticated --> RoutePermission : Inspect object/action
    RoutePermission --> HTTP403 : intelliFlowCan() false
    RoutePermission --> CSRF : POST route
    RoutePermission --> RequestValidation : GET route

    CSRF --> HTTP403 : Invalid X-CSRF-Token
    CSRF --> RequestValidation : Valid CSRF

    RequestValidation --> HTTP422 : MasterDataValidationException
    RequestValidation --> HTTP400 : MasterDataMalformedRequestException
    RequestValidation --> MasterDataService

    MasterDataService --> HTTP409 : MasterDataConflictException
    MasterDataService --> HTTP404 : MasterDataNotFoundException
    MasterDataService --> HTTP500 : Throwable
    MasterDataService --> HTTP200Or201 : Service success

    HTTP200Or201 --> [*]
    HTTP401 --> [*]
    HTTP403 --> [*]
    HTTP400 --> [*]
    HTTP422 --> [*]
    HTTP409 --> [*]
    HTTP404 --> [*]
    HTTP500 --> [*]
```

Permission behavior:

- Admin users pass every registered object/action through `intelliFlowCan()`.
- Create-only users can create records but will receive only `success` and `message` from create because the API deliberately returns `data` only when the user also has read permission.
- Read permission controls collection/detail retrieval and inclusion of returned `data` after create/update.
- Update permission controls the `/update` route.
- Delete permission controls `/deactivate` and setting Vendor `status=INACTIVE` or GL `is_active=N` through `/update`.
- The UI reads permission flags from the Smarty page and hides Create/Edit/Deactivate controls accordingly.
- The server rechecks permissions and does not trust UI flags.

## 10. Vendor Sequence Diagrams

### 10.1 Vendor GET collection

```mermaid
sequenceDiagram
    actor User
    participant View as Smarty View
    participant JS as master_data.js
    participant API as public/api/index.php
    participant Auth as auth/session helpers
    participant Svc as MasterDataService
    participant DB as OracleDatabase
    participant Ora as Oracle VENDORS

    User->>View: Open Vendors tab or submit filter / refresh
    View-->>JS: Rendered controls and page API/CSRF data
    JS->>JS: loadVendors(): loading row, URLSearchParams
    JS->>API: GET /api/index.php/master_data/vendors?search=&status=
    API->>Auth: intelliFlowStartSession(); intelliFlowCurrentUser()
    alt no active session
        API-->>JS: 401 {error: Sign in first}
        JS-->>User: show session-expired error
    else no vendors.read
        API-->>JS: 403 read permission error
        JS-->>User: Vendor error message
    else read permitted
        API->>Svc: listVendors(search,status)
        Svc->>Svc: Trim; validate search/status
        alt invalid search/status
            Svc-->>API: MasterDataValidationException
            API-->>JS: 422 JSON error
        else valid
            Svc->>DB: select(SQL, binds)
            DB->>Ora: OCI parse / named binds / OCI_NO_AUTO_COMMIT
            Ora-->>DB: rows
            DB-->>Svc: associative rows
            Svc-->>API: mapped Vendor arrays
            API-->>JS: 200 {success:true,data:[...]}
            JS->>JS: renderVendors(); renderPagination()
            JS-->>User: 20-record page in table
        end
    end
```

### 10.2 Vendor POST Create

```mermaid
sequenceDiagram
    actor User
    participant JS as master_data.js
    participant API as public/api/index.php
    participant Auth as session/permission/CSRF helpers
    participant Svc as MasterDataService
    participant DB as OracleDatabase
    participant Ora as Oracle VENDORS

    User->>JS: Click vendor-create; openVendor(); fill; submit
    JS->>JS: reportValidity(); build values
    JS->>API: POST /master_data/vendors
    Note over JS,API: JSON body; X-CSRF-Token; credentials same-origin
    API->>Auth: intelliFlowCurrentUser()
    alt 401
        API-->>JS: 401 Sign in first
    else vendors.create denied
        API-->>JS: 403 create permission
    else CSRF invalid
        API-->>JS: 403 Invalid CSRF token
    else permitted
        API->>API: apiMasterDataBody(); ensure JSON object
        alt malformed JSON
            API-->>JS: 400 Provide valid JSON
        else valid JSON
            API->>Svc: createVendor(body)
            Svc->>Svc: validateVendor/create defaults; validate allowed keys
            alt validation failed
                Svc-->>API: MasterDataValidationException
                API-->>JS: 422 JSON error
            else valid
                Svc->>DB: selectOne(UNIQUE check)
                DB->>Ora: SELECT VENDOR_ID WHERE VENDOR_CODE
                Ora-->>DB: existing row or null
                alt duplicate
                    Svc-->>API: MasterDataConflictException
                    API-->>JS: 409 conflict
                else not duplicate
                    Svc->>DB: execute(INSERT, binds)
                    DB->>Ora: OCI parse/bind/OCI_COMMIT_ON_SUCCESS
                    Ora-->>DB: sequence ID and success
                    DB-->>Svc: affected rows
                    Svc->>DB: selectOne(VENDOR_ID WHERE VENDOR_CODE)
                    DB->>Ora: SELECT
                    Ora-->>Svc: inserted ID
                    Svc->>Svc: getVendor(id); mapVendor()
                    alt vendors.read
                        Svc-->>API: mapped Vendor
                        API-->>JS: 201 {success:true,data}
                    else create-only user
                        API-->>JS: 201 {success:true,message}
                    end
                    JS->>JS: close dialog; show success; set search to code; loadVendors()
                    JS-->>User: Success notice and refreshed table/filter
                end
            end
        end
    end
```

### 10.3 Vendor POST Update

```mermaid
sequenceDiagram
    actor User
    participant JS as master_data.js
    participant API as public/api/index.php
    participant Auth as session/permission/CSRF helpers
    participant Svc as MasterDataService
    participant DB as OracleDatabase
    participant Ora as Oracle VENDORS

    User->>JS: Click Edit; getVendor(id); openVendor(record)
    JS->>API: GET /master_data/vendors/{id}
    API->>Auth: session + vendors.read
    alt missing/not found
        API-->>JS: 404 or 403/401
    else permitted
        API->>Svc: getVendor(id)
        Svc->>DB: selectOne
        DB->>Ora: SELECT by VENDOR_ID
        Ora-->>Svc: row/null
        Svc-->>API: mapped Vendor
        API-->>JS: 200 data
        JS->>JS: populate form
    end
    User->>JS: Change fields; submit
    JS->>JS: reportValidity(); diff original record; build partial payload
    JS->>API: POST /master_data/vendors/{id}/update
    API->>Auth: session + vendors.update
    alt update denied
        API-->>JS: 403
    else update allowed
        API->>Auth: validate X-CSRF-Token
        alt CSRF denied
            API-->>JS: 403 Invalid CSRF
        else CSRF valid
            API->>API: apiMasterDataBody()
            alt status=INACTIVE and no vendors.delete
                API-->>JS: 403 deactivate permission
            else allowed
                API->>Svc: updateVendor(id, body)
                Svc->>Svc: validateVendor(false); reject unknown/protected/empty update
                alt 422 validation
                    Svc-->>API: MasterDataValidationException
                    API-->>JS: 422
                else valid
                    Svc->>Svc: getVendor(id)
                    alt 404
                        Svc-->>API: MasterDataNotFoundException
                        API-->>JS: 404
                    else exists
                        opt vendor_code supplied
                            Svc->>DB: selectOne(unique check excluding id)
                            DB->>Ora: SELECT VENDOR_ID WHERE code and id differs
                            Ora-->>Svc: row/null
                            alt duplicate
                                Svc-->>API: Conflict
                                API-->>JS: 409
                            end
                        end
                        Svc->>DB: execute(dynamic UPDATE, binds)
                        DB->>Ora: OCI execute + UPDATED_AT=SYSTIMESTAMP
                        Ora-->>DB: success/ORA-00001
                        alt unique constraint race
                            Svc-->>API: MasterDataConflictException
                            API-->>JS: 409
                        else success
                            Svc->>Svc: getVendor(id)
                            alt vendors.read
                                Svc-->>API: mapped Vendor
                                API-->>JS: 200 {success:true,data}
                            else
                                API-->>JS: 200 {success:true,message}
                            end
                            JS->>JS: close dialog; show success; loadVendors()
                        end
                    end
                end
            end
        end
    end
```

### 10.4 Vendor POST Deactivate

```mermaid
sequenceDiagram
    actor User
    participant JS as master_data.js
    participant API as public/api/index.php
    participant Auth as session/permission/CSRF helpers
    participant Svc as MasterDataService
    participant DB as OracleDatabase
    participant Ora as Oracle VENDORS

    User->>JS: Click Deactivate; native confirm
    alt confirm cancelled
        JS-->>User: No state change
    else confirmed
        JS->>API: POST /master_data/vendors/{id}/deactivate body {}
        API->>Auth: session
        alt 401
            API-->>JS: 401
        else vendors.delete denied
            API-->>JS: 403
        else delete allowed
            API->>Auth: validate X-CSRF-Token
            alt invalid CSRF
                API-->>JS: 403
            else valid
                API->>Svc: deactivateVendor(id)
                Svc->>Svc: getVendor(id)
                Svc->>DB: selectOne(VENDOR_ID...
                DB->>Ora: SELECT by VENDOR_ID
                Ora-->>Svc: row/null
                alt 404
                    Svc-->>API: MasterDataNotFoundException
                    API-->>JS: 404
                else already INACTIVE
                    Svc-->>API: no update; success
                else status active or hold
                    Svc->>DB: execute(UPDATE STATUS/UPDATED_AT)
                    DB->>Ora: UPDATE VENDORS SET STATUS='INACTIVE'
                    Ora-->>DB: success
                    DB-->>Svc: success
                    Svc-->>API: success
                end
                API-->>JS: 200 {success:true,message}
                JS->>JS: show success; loadVendors()
            end
        end
    end
```

## 11. GL Account Sequence Diagrams

### 11.1 GL Account GET collection

```mermaid
sequenceDiagram
    actor User
    participant View as Smarty View
    participant JS as master_data.js
    participant API as public/api/index.php
    participant Auth as session/permission helpers
    participant Svc as MasterDataService
    participant DB as OracleDatabase
    participant Ora as Oracle GL_ACCOUNTS

    User->>View: Open GL Accounts tab / search / filter / refresh
    View-->>JS: Rendered controls
    JS->>JS: setTab(false); loadGL() on first open
    JS->>API: GET /master_data/gl_accounts?search=&active=
    API->>Auth: intelliFlowStartSession(); intelliFlowCurrentUser()
    alt 401
        API-->>JS: 401 Sign in first
    else gl_accounts.read denied
        API-->>JS: 403 read permission
    else permitted
        API->>Svc: listGLAccounts(search,active)
        Svc->>Svc: Trim; validate length/Y-N
        alt 422
            Svc-->>API: MasterDataValidationException
            API-->>JS: 422 JSON
        else valid
            Svc->>DB: select(SQL, binds)
            DB->>Ora: OCI named binds / OCI_NO_AUTO_COMMIT
            Ora-->>DB: rows
            DB-->>Svc: associative rows
            Svc-->>API: mapped GL arrays
            API-->>JS: 200 {success:true,data:[...]}
            JS->>JS: renderGL(); renderPagination()
            JS-->>User: 20-account page
        end
    end
```

### 11.2 GL Account POST Create

```mermaid
sequenceDiagram
    actor User
    participant JS as master_data.js
    participant API as public/api/index.php
    participant Auth as session/permission/CSRF helpers
    participant Svc as MasterDataService
    participant DB as OracleDatabase
    participant Ora as Oracle GL_ACCOUNTS

    User->>JS: Click gl-create; openGL(); submit
    JS->>JS: reportValidity(); build values
    JS->>API: POST /master_data/gl_accounts JSON
    API->>Auth: session lookup
    alt 401
        API-->>JS: 401
    else gl_accounts.create denied
        API-->>JS: 403
    else CSRF invalid
        API-->>JS: 403
    else permitted
        API->>API: apiMasterDataBody()
        alt malformed JSON
            API-->>JS: 400
        else valid object
            API->>Svc: createGLAccount(body)
            Svc->>Svc: validateGLAccount(create); defaults is_active Y
            alt validation failed
                Svc-->>API: MasterDataValidationException
                API-->>JS: 422
            else valid
                Svc->>DB: selectOne(unique account number)
                DB->>Ora: SELECT GL_ACCOUNT_ID
                Ora-->>DB: row/null
                alt duplicate
                    Svc-->>API: Conflict
                    API-->>JS: 409
                else success
                    Svc->>DB: execute(INSERT, binds)
                    DB->>Ora: GL_ACCOUNTS_SEQ.NEXTVAL + OCI_COMMIT_ON_SUCCESS
                    Ora-->>DB: success
                    Svc->>DB: selectOne(ID WHERE account number)
                    DB->>Ora: SELECT
                    Ora-->>Svc: inserted ID
                    Svc->>Svc: getGLAccount(id); mapGLAccount()
                    alt gl_accounts.read
                        API-->>JS: 201 {success:true,data}
                    else
                        API-->>JS: 201 {success:true,message}
                    end
                    JS->>JS: close; success; set search to number; loadGL()
                end
            end
        end
    end
```

### 11.3 GL Account POST Update

```mermaid
sequenceDiagram
    actor User
    participant JS as master_data.js
    participant API as public/api/index.php
    participant Auth as session/permission/CSRF helpers
    participant Svc as MasterDataService
    participant DB as OracleDatabase
    participant Ora as Oracle GL_ACCOUNTS

    User->>JS: Click Edit; getGL(id); openGL(record)
    JS->>API: GET /master_data/gl_accounts/{id}
    API->>Auth: session + gl_accounts.read
    alt missing or denied
        API-->>JS: 404/403/401
    else permitted
        API->>Svc: getGLAccount(id)
        Svc->>DB: selectOne
        DB->>Ora: SELECT by GL_ACCOUNT_ID
        Ora-->>Svc: row/null
        Svc-->>API: mapped GL account
        API-->>JS: 200 data
        JS->>JS: populate form
    end
    User->>JS: Change fields; submit
    JS->>JS: diff original; build partial payload
    JS->>API: POST /master_data/gl_accounts/{id}/update
    API->>Auth: session + gl_accounts.update
    alt denied
        API-->>JS: 403
    else allowed
        API->>Auth: validate CSRF
        alt invalid
            API-->>JS: 403
        else valid
            API->>API: parse JSON object
            alt is_active=N and no gl_accounts.delete
                API-->>JS: 403 deactivation permission
            else allowed
                API->>Svc: updateGLAccount(id,body)
                Svc->>Svc: validate fields; reject protected/unknown/empty
                alt validation failed
                    Svc-->>API: 422 exception
                    API-->>JS: 422
                else valid
                    Svc->>Svc: getGLAccount(id)
                    alt not found
                        API-->>JS: 404
                    else exists
                        opt account_number supplied
                            Svc->>DB: unique check excluding id
                            DB->>Ora: SELECT
                            Ora-->>Svc: row/null
                            alt duplicate
                                API-->>JS: 409
                            end
                        end
                        Svc->>DB: execute(dynamic UPDATE, binds)
                        DB->>Ora: UPDATE + UPDATED_AT=SYSTIMESTAMP
                        Ora-->>DB: success/ORA-00001
                        alt race duplicate
                            API-->>JS: 409
                        else success
                            Svc->>Svc: getGLAccount(id)
                            alt gl_accounts.read
                                API-->>JS: 200 data
                            else
                                API-->>JS: 200 message
                            end
                            JS->>JS: close; success; loadGL()
                        end
                    end
                end
            end
        end
    end
```

### 11.4 GL Account POST Deactivate

```mermaid
sequenceDiagram
    actor User
    participant JS as master_data.js
    participant API as public/api/index.php
    participant Auth as session/permission/CSRF helpers
    participant Svc as MasterDataService
    participant DB as OracleDatabase
    participant Ora as Oracle GL_ACCOUNTS

    User->>JS: Click Deactivate; native confirm
    alt cancelled
        JS-->>User: No state change
    else confirmed
        JS->>API: POST /master_data/gl_accounts/{id}/deactivate body {}
        API->>Auth: session
        alt 401
            API-->>JS: 401
        else gl_accounts.delete denied
            API-->>JS: 403
        else allowed
            API->>Auth: validate CSRF
            alt invalid
                API-->>JS: 403
            else valid
                API->>Svc: deactivateGLAccount(id)
                Svc->>Svc: getGLAccount(id)
                Svc->>DB: selectOne
                DB->>Ora: SELECT by GL_ACCOUNT_ID
                Ora-->>Svc: row/null
                alt not found
                    API-->>JS: 404
                else already inactive
                    Svc-->>API: success with no update
                else active
                    Svc->>DB: execute(UPDATE IS_ACTIVE/UPDATED_AT)
                    DB->>Ora: UPDATE GL_ACCOUNTS SET IS_ACTIVE='N'
                    Ora-->>DB: success
                    Svc-->>API: success
                end
                API-->>JS: 200 {success:true,message}
                JS->>JS: show success; loadGL()
            end
        end
    end
```

## 12. UI Button-to-Method Mapping

### Vendor actions

| Action | HTML element ID | JavaScript event handler | JavaScript function | HTTP method | API endpoint | PHP route/service | UI result |
|---|---|---|---|---|---|---|---|
| Open Vendors tab | `#vendors-tab` | `click` | inline `setTab(true)` | None | None | None | Vendor panel shown; Vendors tab selected. Vendor records load at script initialization via `loadVendors()` if `#vendor-filters` exists. |
| Search Vendors | `#vendor-filters` | `submit`; vendor-search Enter or Search button | inline handler; `loadVendors()` | GET | `/master_data/vendors?search=<text>[&status=<status>]` | `public/api/index.php` GET route; `MasterDataService::listVendors()` | Page reset to 1, loading row, vendor table refreshed. |
| Filter by status | `#vendor-status` | `change` | `loadVendors()` | GET | `/master_data/vendors?status=<ACTIVE|INACTIVE|ON_HOLD>` | GET route; `listVendors()` | Clear-filter visibility updates; page reset and table refresh. |
| Navigate pagination | Dynamic `.pagination-button` nodes | dynamically attached `click` | inline callback calls `renderVendors()` | None | None | None | `vendorPage.page` changes and only 20 cached records are rendered. |
| Refresh Vendors | `#vendor-refresh` | `click` | `loadVendors()` | GET | `/master_data/vendors?...` | GET route; `listVendors()` | Reload current search/status and first page when filters change. |
| Clear Vendor filters | `#vendor-clear` | `click` | inline clear plus `loadVendors()` | GET | `/master_data/vendors` | `listVendors()` | Search/status cleared and table refreshed. |
| Create Vendor | `#vendor-create` | `click` | `openVendor()` | None | None | None | Reset form and open `#vendor-editor`. |
| Submit Create Vendor | `#vendor-form` | `submit` | inline handler + `submitForm()` | POST | `/master_data/vendors` | POST route; `createVendor()` | Success closes dialog, sets search to created code, and reloads. Errors remain in form. |
| View Vendor | Dynamic row button `data-action=vendor-view` | delegated `click` on `#vendor-rows` | `getVendor(id)` + `showDetails()` | GET | `/master_data/vendors/{id}` | GET route; `getVendor()` | Details dialog populated. |
| Edit Vendor | Dynamic row button `data-action=vendor-edit` | delegated `click` | `getVendor(id)` + `openVendor(record)` | GET | `/master_data/vendors/{id}` | GET route; `getVendor()` | Edit dialog populated. Tax ID is blank and not returned. |
| Submit Update Vendor | `#vendor-form` | `submit` | inline diff handler + `submitForm()` | POST | `/master_data/vendors/{id}/update` | POST route; `updateVendor()` | Success closes dialog and reloads. Setting `status=INACTIVE` requires delete permission. |
| Click Deactivate Vendor | Dynamic row button `data-action=vendor-deactivate` | delegated `click` | inline handler | None at click | None | None | Native confirm dialog opened. |
| Confirm Deactivation | Native `window.confirm()` | confirmation decision | inline handler; `api()` | POST | `/master_data/vendors/{id}/deactivate` | POST route; `deactivateVendor()` | Success notice and list reload; button disabled during request. |
| Cancel Create/Edit Vendor | `#vendor-cancel`, `#vendor-close` | `click` | inline `dialog.close()` | None | None | None | Dialog closes unless submission is in progress. |
| Close Details dialog | `#record-dialog-close` | `click` | inline `record-dialog.close()` | None | None | None | Details dialog closes. |

### GL Account actions

| Action | HTML element ID | JavaScript event handler | JavaScript function | HTTP method | API endpoint | PHP route/service | UI result |
|---|---|---|---|---|---|---|---|
| Open GL Accounts tab | `#gl-tab` | `click` | `setTab(false)` | GET on first open only | `/master_data/gl_accounts` | GET route; `listGLAccounts()` | GL panel shown; lazy first load if `glLoaded=false`. |
| Search GL Accounts | `#gl-filters` | `submit` | inline handler; `loadGL()` | GET | `/master_data/gl_accounts?search=<text>[&active=<Y|N>]` | GET route; `listGLAccounts()` | Page reset, loading row, GL table refreshed. |
| Filter active status | `#gl-active` | `change` | `loadGL()` | GET | `/master_data/gl_accounts?active=<Y|N>` | GET route; `listGLAccounts()` | Clear-filter visibility updates and table refreshes. |
| Navigate pagination | Dynamic `.pagination-button` nodes | dynamically attached `click` | inline callback calls `renderGL()` | None | None | None | `glPage.page` changes and 20 cached records are rendered. |
| Refresh GL Accounts | `#gl-refresh` | `click` | `loadGL()` | GET | `/master_data/gl_accounts?...` | GET route; `listGLAccounts()` | Reload current search/active filter. |
| Clear GL filters | `#gl-clear` | `click` | inline clear plus `loadGL()` | GET | `/master_data/gl_accounts` | `listGLAccounts()` | Search/status cleared and table refreshed. |
| Create GL Account | `#gl-create` | `click` | `openGL()` | None | None | None | Reset form and open `#gl-editor`. |
| Submit Create GL Account | `#gl-form` | `submit` | inline handler + `submitForm()` | POST | `/master_data/gl_accounts` | POST route; `createGLAccount()` | Success closes dialog, sets search to created number, and reloads. |
| View GL Account | Dynamic row button `data-action=gl-view` | delegated `click` | `getGL(id)` + `showDetails()` | GET | `/master_data/gl_accounts/{id}` | GET route; `getGLAccount()` | Details dialog populated. |
| Edit GL Account | Dynamic row button `data-action=gl-edit` | delegated `click` | `getGL(id)` + `openGL(record)` | GET | `/master_data/gl_accounts/{id}` | GET route; `getGLAccount()` | Edit dialog populated. |
| Submit Update GL Account | `#gl-form` | `submit` | inline diff handler + `submitForm()` | POST | `/master_data/gl_accounts/{id}/update` | POST route; `updateGLAccount()` | Success closes dialog and reloads; `is_active=N` requires delete permission. |
| Click Deactivate GL Account | Dynamic row button `data-action=gl-deactivate` | delegated `click` | inline handler | None at click | None | None | Native confirm dialog opened. |
| Confirm Deactivation | Native `window.confirm()` | confirmation decision | inline handler; `api()` | POST | `/master_data/gl_accounts/{id}/deactivate` | POST route; `deactivateGLAccount()` | Success notice and list reload; button disabled during request. |
| Cancel Create/Edit GL Account | `#gl-cancel`, `#gl-close` | `click` | inline `dialog.close()` | None | None | None | Dialog closes unless submission is in progress. |
| Close Details dialog | `#record-dialog-close` | `click` | inline `record-dialog.close()` | None | None | None | Details dialog closes. |

## 13. Database Execution Mapping

### Oracle gateway behavior

`intelliFlowDatabase()` creates one `OracleDatabase` per PHP request and returns the cached static instance only for that request. `OracleDatabase::select()`:

- Allows only `SELECT` or `WITH`.
- Calls `oci_parse()`.
- Calls `OCI_NO_AUTO_COMMIT` on execute.
- Fetches rows as associative arrays.
- Frees the OCI statement.

`OracleDatabase::execute()`:

- Rejects `SELECT` and `WITH`.
- Calls `oci_parse()` and named binding.
- Uses `OCI_COMMIT_ON_SUCCESS` outside an explicit transaction.
- Uses `OCI_NO_AUTO_COMMIT` only when an explicit transaction is active.
- Returns `oci_num_rows()`.

Bind names are normalized and checked against placeholders. The SQL in `MasterDataService` is constant or dynamically built only from reviewed column mappings; request values enter through bind parameters.

`MasterDataService` does not call `beginTransaction()`, `commit()`, or `rollback()`. INSERT and UPDATE statements therefore commit individually through the OCI gateway. Create is two statements (INSERT, then SELECT) but has no explicit cross-statement transaction.

### Vendor operations

| Service method | Abstraction method | SQL operation | Table/sequence | Bind parameters | Transaction/result mapping |
|---|---|---|---|---|---|
| `listVendors()` | `OracleDatabase::select()` | `SELECT VENDOR_ID,...,STATUS FROM VENDORS` plus optional ILIKE-equivalent Oracle `LOWER(...) LIKE LOWER(:search)` and `STATUS=:status`, ordered by code | `VENDORS` | `search`, `status` | No transaction; `oci_fetch_all`; map through `mapVendor()` |
| `getVendor()` | `selectOne()` | `SELECT ... FROM VENDORS WHERE VENDOR_ID=:id` | `VENDORS` | `id` | Null becomes `MasterDataNotFoundException`; row maps through `mapVendor()` |
| `ensureUniqueVendorCode()` | `selectOne()` | `SELECT VENDOR_ID FROM VENDORS WHERE VENDOR_CODE=:code [AND VENDOR_ID<>:id]` | `VENDORS` | `code`, optional `id` | Existing row becomes `MasterDataConflictException` |
| `createVendor()` | `execute()` then `selectOne()` then `getVendor()` | `INSERT INTO VENDORS (... TAX_ID ...) VALUES (VENDORS_SEQ.NEXTVAL, ...)`; then lookup and GET | `VENDORS`, `VENDORS_SEQ` | Vendor values; code lookup | One OCI auto-commit on INSERT; then separate SELECTs; sequence starts at 1000 |
| `updateVendor()` | `execute()` then `getVendor()` | Dynamic `UPDATE VENDORS SET ... , UPDATED_AT=SYSTIMESTAMP WHERE VENDOR_ID=:id` | `VENDORS` | `id`; `value_<field>` for supplied fields | One OCI auto-commit; unique constraint race is converted to 409; return mapped row |
| `deactivateVendor()` | `getVendor()` then `execute()` | `UPDATE VENDORS SET STATUS='INACTIVE', UPDATED_AT=SYSTIMESTAMP WHERE VENDOR_ID=:id` | `VENDORS` | `id` | UPDATE is auto-committed only when status is not already INACTIVE |

Vendor validation includes required `vendor_code`, `vendor_name`; text limits, enum values, 3-letter currency, valid email, allowed keys, nullability, and protected `vendor_id`/`intacct_vendor_id` keys.

### GL Account operations

| Service method | Abstraction method | SQL operation | Table/sequence | Bind parameters | Transaction/result mapping |
|---|---|---|---|---|---|
| `listGLAccounts()` | `select()` | `SELECT GL_ACCOUNT_ID,...,IS_ACTIVE FROM GL_ACCOUNTS` plus optional `LOWER(ACCOUNT_NUMBER/NAME) LIKE LOWER(:search)` and `IS_ACTIVE=:active`, ordered by number | `GL_ACCOUNTS` | `search`, `active` | No transaction; map through `mapGLAccount()` |
| `getGLAccount()` | `selectOne()` | `SELECT ... FROM GL_ACCOUNTS WHERE GL_ACCOUNT_ID=:id` | `GL_ACCOUNTS` | `id` | Null becomes not found; maps `active` boolean |
| `ensureUniqueAccountNumber()` | `selectOne()` | `SELECT GL_ACCOUNT_ID FROM GL_ACCOUNTS WHERE ACCOUNT_NUMBER=:number [AND GL_ACCOUNT_ID<>:id]` | `GL_ACCOUNTS` | `number`, optional `id` | Existing row becomes conflict |
| `createGLAccount()` | `execute()` then `selectOne()` then `getGLAccount()` | `INSERT INTO GL_ACCOUNTS (...) VALUES (GL_ACCOUNTS_SEQ.NEXTVAL, ...)`; then lookup and GET | `GL_ACCOUNTS`, `GL_ACCOUNTS_SEQ` | Account values; number lookup | One OCI auto-commit on INSERT; sequence starts at 2000 |
| `updateGLAccount()` | `execute()` then `getGLAccount()` | Dynamic `UPDATE GL_ACCOUNTS SET ... , UPDATED_AT=SYSTIMESTAMP WHERE GL_ACCOUNT_ID=:id` | `GL_ACCOUNTS` | `id`; `value_<field>` | One OCI auto-commit; unique race becomes 409; return mapped row |
| `deactivateGLAccount()` | `getGLAccount()` then `execute()` | `UPDATE GL_ACCOUNTS SET IS_ACTIVE='N', UPDATED_AT=SYSTIMESTAMP WHERE GL_ACCOUNT_ID=:id` | `GL_ACCOUNTS` | `id` | UPDATE is auto-committed only when active is Y |

GL validation includes required `account_number`, `account_name`, `account_type`; text limits; enum account type; `is_active` Y/N; allowed keys; and protected `gl_account_id`/`intacct_gl_account_id` keys.

## 14. Client-Side State Management

### Variables and responsibility

| State | Exact implementation |
|---|---|
| Permission flags | `perms.vendors.*` and `perms.gl.*`, copied from `data-*` attributes on `#master-data-app`. |
| Tab availability | `hasVendors = !!document.getElementById('vendor-filters')`, `hasGL = !!document.getElementById('gl-filters')`. |
| Load state | `vendorsLoaded`, `glLoaded`; GL is lazy-loaded once. |
| Page size | `pageSize = 20`. |
| Vendor collection/filter/page | `vendorPage = { records, page, query, requestId }`. |
| GL collection/filter/page | `glPage = { records, page, query, requestId }`. |
| Search/status filters | DOM values in `#vendor-search`, `#vendor-status`, `#gl-search`, `#gl-active`. |
| Selected/edited record | Form `dataset.id` and `dataset.original`; no separate global selected-record object. |
| Modal submission state | `form.dataset.submitting` set true/false and submit button disabled. |
| Loading state | Table body replaced with `Loading vendors...` or `Loading GL accounts...`. |
| Error state | `#vendor-error`, `#gl-error`, `#vendor-form-error`, `#gl-form-error`, or global `#master-data-message`. |
| Success state | `showMessage(text, false)` uses `notice--success`. |
| Details state | `showDetails()` replaces `#record-details` and calls `#record-dialog.showModal()`. |

`renderPagination()` paginates records already returned by the server. It does not send a `page` or `pageSize` request parameter. Search and status are server-side filters; pagination is client-side.

Actions that trigger HTTP requests:

- `loadVendors()` GET collection.
- `loadGL()` GET collection.
- `getVendor()` and `getGL()` GET detail.
- Create POST, update POST, and deactivate POST.

Actions that only change UI state:

- `setTab()` toggles tab/panel classes and lazy-loads GL on first open.
- Pagination button callbacks change `state.page` and call a render function.
- `openVendor()` and `openGL()` populate and open dialogs.
- Cancel/close/Escape close dialogs.
- Native confirmation decides whether deactivate proceeds.
- Details dialog close only closes the dialog.

Form validation is split: native `reportValidity()` plus HTML required/length constraints run in the browser, then service rules validate the JSON again on the server.

## 15. Error Handling and State Transitions

`api()` sets `Accept: application/json`, `Content-Type: application/json`, and `X-CSRF-Token` for every non-GET request. It uses `credentials: 'same-origin'`.

Supported response handling:

| Status | Browser result |
|---|---|
| 200 | JSON success; update, deactivate, and GET detail/list rendered or refreshed. |
| 201 | Create success; close dialog and refresh. |
| 400 | `data.error` or malformed-request fallback in form/global notice. |
| 401 | "Your session has expired. Sign in again." |
| 403 | API `error`, or generic no-permission fallback. |
| 404 | Not-found API `error`, or generic record-not-found fallback. |
| 409 | Duplicate/conflict API `error`, or generic conflicting-record fallback. |
| 422 | Validation API `error`, or generic form retry fallback. |
| 500/other | API `error`, or generic request-failed fallback. |
| Network failure | "Unable to reach the server. Check your connection and try again." |
| Invalid/non-JSON | Invalid response or request failed fallback. |

Server-supported exceptions:

- `MasterDataMalformedRequestException` -> 400.
- `MasterDataValidationException` -> 422.
- `MasterDataConflictException` -> 409.
- `MasterDataNotFoundException` -> 404.
- `Throwable` -> logged, 500 generic response.

GET query validation can return 422 for invalid search/status/active values. POST JSON malformed or non-object is 400/422 as implemented by `apiMasterDataBody()`.

## 16. End-to-End Execution Walkthrough

1. `public/master_data/index.php` calls `intelliFlowRequireUser()`. If unauthenticated it redirects to login.
2. The page calls `intelliFlowCan()` for six Vendor/GL permissions and renders `master_data/master_data.tpl`.
3. Smarty emits `data-api`, `data-csrf`, and permission data attributes on `#master-data-app`.
4. `master_data.js` copies permission flags, initializes page-state objects, and either loads Vendors immediately or lazy-loads GL on first tab open.
5. A UI event calls `loadVendors()`, `loadGL()`, `getVendor()`, `getGL()`, `submitForm()`, or the deactivate handler.
6. `api()` sends a same-origin fetch to `app.dataset.api + path`.
7. `public/api/index.php` starts the PHP session and resolves `intelliFlowCurrentUser()`.
8. The PHP route checks the relevant CRUD permission. POST routes check CSRF after the primary operation permission. Vendor/GL update then adds a delete-permission check when setting the record inactive.
9. The route parses JSON for writes and invokes `MasterDataService`.
10. The service validates and maps request fields, executes uniqueness checks as needed, then executes bound SQL through `OracleDatabase`.
11. Oracle processes the bind parameters and returns rows or OCI errors. Unique violations are translated to 409 where handled by `executeWrite()` or prechecked uniqueness queries.
12. The service maps Oracle columns to API field names and reloads the record for create/update.
13. `apiReply()` emits no-store JSON and exits.
14. `api()` converts HTTP status and JSON into success or a user-facing error.
15. The JS closes/modifies dialogs, shows success/error notices, updates cached arrays, or rerenders the table/pagination.

## 17. Summary

The implemented flow is a thin API-router architecture with a substantial browser-side controller and a stateful service/model layer. The UI is permission-aware but the server remains authoritative. Master Data writes are simple OCI auto-commit statements, not explicit service-level transactions.

**Architecture inconsistencies and implementation gaps:**

- There is no formal MVC framework: `public/api/index.php` combines routing, authorization, parsing, response policy, and service orchestration.
- Pagination is not server-side. The API returns the complete filtered collection and the browser slices it into 20-record pages.
- Tax IDs are accepted and persisted but `mapVendor()` never returns them, and the edit UI deliberately leaves the field blank.
- `createVendor()` and `createGLAccount()` perform INSERT then separate SELECTs without an explicit transaction.
- The UI does not call the dedicated detail route before create/edit? Edit and view do call it; create and pagination do not.
- The no-read-but-create response behavior is implemented server-side, while normal UI controls remove create forms if read permission is absent unless create is separately true. Vendor/GL template dialogs are present for create or read/update combinations.
- Native `window.confirm()` is used rather than a custom confirmation dialog.
- Record details uses the shared `#record-dialog`; no separate View API loading state is shown, but API errors are promoted as global notices.
