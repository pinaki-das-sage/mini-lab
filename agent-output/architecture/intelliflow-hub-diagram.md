---
ID: 000
Origin: 000
UUID: 1f6a0d4c
Status: Active
---

# IntelliFlow Hub architecture diagram

```mermaid
flowchart LR
    Browser[Browser: HTML / JavaScript] --> Public[PHP public entry points]
    Public --> Common[Shared layout and OCI8 gateway]
    Public --> T1[Team 1: Master Data]
    Public --> T2[Team 2: Ingestion]
    Public --> T3[Team 3: Approvals]
    Public --> T4[Team 4: Dashboard and Export]
    T1 --> Oracle[(Local Oracle schema)]
    T2 --> Oracle
    T3 --> Oracle
    T4 --> Oracle
    T2 -. server-side cURL only .-> LLM[LLM API]
    T4 -. payload preview, no live call .-> Intacct[Sage Intacct REST contracts]
```
