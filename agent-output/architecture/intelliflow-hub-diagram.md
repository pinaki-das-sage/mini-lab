---
ID: 000
Origin: 000
UUID: 1f6a0d4c
Status: Active
---

# IntelliFlow Hub architecture diagram

```mermaid
flowchart LR
    Browser[Browser: HTML / JavaScript] --> Public[PHP public entry points and JSON user API]
    Public --> Views[Smarty templates and shared layout]
    Public --> Users[Login, user CRUD and permissions]
    Users --> DB[Shared OCI8 gateway]
    DB --> Oracle[(Oracle development schema)]
    Migrations[PHP migration runner] --> DB
    Public --> Teams[Four team starter pages]
    Teams -. planned .-> T1[Master Data]
    Teams -. planned .-> T2[Ingestion]
    Teams -. planned .-> T3[Approvals]
    Teams -. planned .-> T4[Dashboard and Export]
    T1 -. planned .-> DB
    T2 -. planned .-> DB
    T3 -. planned .-> DB
    T4 -. planned .-> DB
    T2 -. future server-side call .-> LLM[LLM API]
    T4 -. future payload preview only .-> Intacct[Sage Intacct REST contracts]
```
