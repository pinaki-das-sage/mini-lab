-- Purpose: Creates or refreshes deterministic local development data for IntelliFlow Hub dashboards and payload exercises.
-- @author    Pinaki Das <pinaki.das@sage.com>
-- @copyright 2026 Sage Intacct Corporation, All Rights Reserved
--
-- Prerequisite: Run schema.sql first in a disposable development schema.
-- This script is idempotent for its reserved VEND-*, GL-*, and SEED-INV-* records.
-- It creates 50 vendors, 50 GL accounts, 50 invoice headers, 100 invoice lines,
-- and audit history for the approved invoices. It does not delete non-seed data.

WHENEVER SQLERROR EXIT SQL.SQLCODE ROLLBACK;

DECLARE
    l_vendor_id       VENDORS.VENDOR_ID%TYPE;
    l_gl_account_id   GL_ACCOUNTS.GL_ACCOUNT_ID%TYPE;
    l_gl_account_id_2 GL_ACCOUNTS.GL_ACCOUNT_ID%TYPE;
    l_invoice_id      INVOICES.INVOICE_ID%TYPE;
    l_vendor_code     VENDORS.VENDOR_CODE%TYPE;
    l_gl_number       GL_ACCOUNTS.ACCOUNT_NUMBER%TYPE;
    l_invoice_number  INVOICES.INVOICE_NUMBER%TYPE;
    l_invoice_date    DATE;
    l_due_date        DATE;
    l_subtotal        NUMBER(18, 2);
    l_tax             NUMBER(18, 2);
    l_total           NUMBER(18, 2);
    l_status          INVOICES.STATUS%TYPE;
BEGIN
    FOR i IN 1 .. 50 LOOP
        l_vendor_code := 'VEND-' || TO_CHAR(i, 'FM000');

        MERGE INTO VENDORS target
        USING (SELECT l_vendor_code AS vendor_code FROM DUAL) source
        ON (target.VENDOR_CODE = source.VENDOR_CODE)
        WHEN MATCHED THEN UPDATE SET
            target.VENDOR_NAME = 'Seed Vendor ' || TO_CHAR(i, 'FM00'),
            target.LEGAL_NAME = 'Seed Vendor ' || TO_CHAR(i, 'FM00') || ' LLC',
            target.EMAIL_ADDRESS = 'vendor' || TO_CHAR(i, 'FM00') || '@example.test',
            target.PHONE_NUMBER = '+1-555-010-' || TO_CHAR(i, 'FM00'),
            target.TAX_ID = 'TAX-' || TO_CHAR(i, 'FM0000'),
            target.PAYMENT_TERM_CODE = CASE MOD(i, 5)
                WHEN 0 THEN 'DUE_ON_RECEIPT'
                WHEN 1 THEN 'NET15'
                WHEN 2 THEN 'NET30'
                WHEN 3 THEN 'NET45'
                ELSE 'NET60'
            END,
            target.INTACCT_VENDOR_ID = 'INTACCT-VENDOR-' || TO_CHAR(i, 'FM000'),
            target.STATUS = CASE WHEN MOD(i, 10) = 0 THEN 'ON_HOLD' ELSE 'ACTIVE' END,
            target.UPDATED_AT = SYSTIMESTAMP
        WHEN NOT MATCHED THEN INSERT (
            VENDOR_ID, VENDOR_CODE, VENDOR_NAME, LEGAL_NAME, EMAIL_ADDRESS,
            PHONE_NUMBER, TAX_ID, PAYMENT_TERM_CODE, CURRENCY_CODE,
            INTACCT_VENDOR_ID, STATUS
        ) VALUES (
            VENDORS_SEQ.NEXTVAL, l_vendor_code, 'Seed Vendor ' || TO_CHAR(i, 'FM00'),
            'Seed Vendor ' || TO_CHAR(i, 'FM00') || ' LLC',
            'vendor' || TO_CHAR(i, 'FM00') || '@example.test',
            '+1-555-010-' || TO_CHAR(i, 'FM00'), 'TAX-' || TO_CHAR(i, 'FM0000'),
            CASE MOD(i, 5)
                WHEN 0 THEN 'DUE_ON_RECEIPT'
                WHEN 1 THEN 'NET15'
                WHEN 2 THEN 'NET30'
                WHEN 3 THEN 'NET45'
                ELSE 'NET60'
            END,
            'USD', 'INTACCT-VENDOR-' || TO_CHAR(i, 'FM000'),
            CASE WHEN MOD(i, 10) = 0 THEN 'ON_HOLD' ELSE 'ACTIVE' END
        );

        l_gl_number := 'GL-' || TO_CHAR(i, 'FM0000');

        MERGE INTO GL_ACCOUNTS target
        USING (SELECT l_gl_number AS account_number FROM DUAL) source
        ON (target.ACCOUNT_NUMBER = source.ACCOUNT_NUMBER)
        WHEN MATCHED THEN UPDATE SET
            target.ACCOUNT_NAME = 'Seed Expense Account ' || TO_CHAR(i, 'FM00'),
            target.ACCOUNT_TYPE = 'EXPENSE',
            target.INTACCT_GL_ACCOUNT_ID = 'INTACCT-GL-' || TO_CHAR(i, 'FM0000'),
            target.IS_ACTIVE = CASE WHEN MOD(i, 12) = 0 THEN 'N' ELSE 'Y' END,
            target.UPDATED_AT = SYSTIMESTAMP
        WHEN NOT MATCHED THEN INSERT (
            GL_ACCOUNT_ID, ACCOUNT_NUMBER, ACCOUNT_NAME, ACCOUNT_TYPE,
            INTACCT_GL_ACCOUNT_ID, IS_ACTIVE
        ) VALUES (
            GL_ACCOUNTS_SEQ.NEXTVAL, l_gl_number,
            'Seed Expense Account ' || TO_CHAR(i, 'FM00'), 'EXPENSE',
            'INTACCT-GL-' || TO_CHAR(i, 'FM0000'),
            CASE WHEN MOD(i, 12) = 0 THEN 'N' ELSE 'Y' END
        );
    END LOOP;

    FOR i IN 1 .. 50 LOOP
        l_vendor_code := 'VEND-' || TO_CHAR(i, 'FM000');
        l_invoice_number := 'SEED-INV-' || TO_CHAR(i, 'FM000');
        l_invoice_date := TRUNC(SYSDATE) - MOD(i, 45);
        l_due_date := l_invoice_date + 30;
        l_subtotal := 100 + (i * 19.50);
        l_tax := ROUND(l_subtotal * 0.08, 2);
        l_total := l_subtotal + l_tax;
        l_status := CASE MOD(i, 5)
            WHEN 0 THEN 'APPROVED'
            WHEN 1 THEN 'PENDING_APPROVAL'
            WHEN 2 THEN 'DRAFT'
            WHEN 3 THEN 'REJECTED'
            ELSE 'EXTRACTED'
        END;

        SELECT VENDOR_ID
          INTO l_vendor_id
          FROM VENDORS
         WHERE VENDOR_CODE = l_vendor_code;

        MERGE INTO INVOICES target
        USING (
            SELECT l_vendor_id AS vendor_id, l_invoice_number AS invoice_number FROM DUAL
        ) source
        ON (target.VENDOR_ID = source.vendor_id AND target.INVOICE_NUMBER = source.invoice_number)
        WHEN MATCHED THEN UPDATE SET
            target.EXTERNAL_REFERENCE = 'PO-SEED-' || TO_CHAR(i, 'FM000'),
            target.INVOICE_DATE = l_invoice_date,
            target.DUE_DATE = l_due_date,
            target.SUBTOTAL_AMOUNT = l_subtotal,
            target.TAX_AMOUNT = l_tax,
            target.TOTAL_AMOUNT = l_total,
            target.STATUS = l_status,
            target.SOURCE_FILENAME = 'seed-invoice-' || TO_CHAR(i, 'FM000') || '.pdf',
            target.AI_EXTRACTION_JSON = '{"source":"seed_data.sql","seedInvoice":' || TO_CHAR(i) || '}',
            target.EXTRACTION_CONFIDENCE = 92.50,
            -- Approved is deliberately not synonymous with exported. Team 4 needs
            -- these records available for payload-preview exercises.
            target.INTACCT_BILL_ID = NULL,
            target.EXPORTED_AT = NULL,
            target.UPDATED_AT = SYSTIMESTAMP
        WHEN NOT MATCHED THEN INSERT (
            INVOICE_ID, VENDOR_ID, INVOICE_NUMBER, EXTERNAL_REFERENCE,
            INVOICE_DATE, DUE_DATE, CURRENCY_CODE, SUBTOTAL_AMOUNT, TAX_AMOUNT,
            TOTAL_AMOUNT, STATUS, SOURCE_FILENAME, AI_EXTRACTION_JSON,
            EXTRACTION_CONFIDENCE, INTACCT_BILL_ID
        ) VALUES (
            INVOICES_SEQ.NEXTVAL, l_vendor_id, l_invoice_number,
            'PO-SEED-' || TO_CHAR(i, 'FM000'), l_invoice_date, l_due_date,
            'USD', l_subtotal, l_tax, l_total, l_status,
            'seed-invoice-' || TO_CHAR(i, 'FM000') || '.pdf',
            '{"source":"seed_data.sql","seedInvoice":' || TO_CHAR(i) || '}',
            92.50,
            NULL
        );

        SELECT INVOICE_ID
          INTO l_invoice_id
          FROM INVOICES
         WHERE VENDOR_ID = l_vendor_id
           AND INVOICE_NUMBER = l_invoice_number;

        SELECT GL_ACCOUNT_ID
          INTO l_gl_account_id
          FROM GL_ACCOUNTS
         WHERE ACCOUNT_NUMBER = 'GL-' || TO_CHAR(MOD(i - 1, 50) + 1, 'FM0000');

        SELECT GL_ACCOUNT_ID
          INTO l_gl_account_id_2
          FROM GL_ACCOUNTS
         WHERE ACCOUNT_NUMBER = 'GL-' || TO_CHAR(MOD(i, 50) + 1, 'FM0000');

        MERGE INTO INVOICE_ITEMS target
        USING (SELECT l_invoice_id AS invoice_id, 1 AS line_number FROM DUAL) source
        ON (target.INVOICE_ID = source.invoice_id AND target.LINE_NUMBER = source.line_number)
        WHEN MATCHED THEN UPDATE SET
            target.DESCRIPTION = 'Seed services for ' || l_vendor_code,
            target.QUANTITY = 1,
            target.UNIT_PRICE = ROUND(l_subtotal * 0.60, 2),
            target.LINE_AMOUNT = ROUND(l_subtotal * 0.60, 2),
            target.GL_ACCOUNT_ID = l_gl_account_id,
            target.TAX_CODE = 'SALES_TAX',
            target.PROJECT_CODE = 'TRAINING',
            target.UPDATED_AT = SYSTIMESTAMP
        WHEN NOT MATCHED THEN INSERT (
            INVOICE_ITEM_ID, INVOICE_ID, LINE_NUMBER, DESCRIPTION, QUANTITY,
            UNIT_PRICE, LINE_AMOUNT, GL_ACCOUNT_ID, TAX_CODE, PROJECT_CODE
        ) VALUES (
            INVOICE_ITEMS_SEQ.NEXTVAL, l_invoice_id, 1,
            'Seed services for ' || l_vendor_code, 1, ROUND(l_subtotal * 0.60, 2),
            ROUND(l_subtotal * 0.60, 2), l_gl_account_id, 'SALES_TAX', 'TRAINING'
        );

        MERGE INTO INVOICE_ITEMS target
        USING (SELECT l_invoice_id AS invoice_id, 2 AS line_number FROM DUAL) source
        ON (target.INVOICE_ID = source.invoice_id AND target.LINE_NUMBER = source.line_number)
        WHEN MATCHED THEN UPDATE SET
            target.DESCRIPTION = 'Seed subscription for ' || l_vendor_code,
            target.QUANTITY = 1,
            target.UNIT_PRICE = l_subtotal - ROUND(l_subtotal * 0.60, 2),
            target.LINE_AMOUNT = l_subtotal - ROUND(l_subtotal * 0.60, 2),
            target.GL_ACCOUNT_ID = l_gl_account_id_2,
            target.TAX_CODE = 'SALES_TAX',
            target.PROJECT_CODE = 'TRAINING',
            target.UPDATED_AT = SYSTIMESTAMP
        WHEN NOT MATCHED THEN INSERT (
            INVOICE_ITEM_ID, INVOICE_ID, LINE_NUMBER, DESCRIPTION, QUANTITY,
            UNIT_PRICE, LINE_AMOUNT, GL_ACCOUNT_ID, TAX_CODE, PROJECT_CODE
        ) VALUES (
            INVOICE_ITEMS_SEQ.NEXTVAL, l_invoice_id, 2,
            'Seed subscription for ' || l_vendor_code, 1,
            l_subtotal - ROUND(l_subtotal * 0.60, 2),
            l_subtotal - ROUND(l_subtotal * 0.60, 2),
            l_gl_account_id_2, 'SALES_TAX', 'TRAINING'
        );

        IF l_status = 'APPROVED' THEN
            INSERT INTO APPROVAL_LOGS (
                APPROVAL_LOG_ID, INVOICE_ID, APPROVAL_LEVEL, ACTION_TYPE, ACTED_BY, COMMENTS
            )
            SELECT APPROVAL_LOGS_SEQ.NEXTVAL, l_invoice_id, 1, 'SUBMITTED', 'seed.requester',
                   'Seed invoice submitted for approval.'
              FROM DUAL
             WHERE NOT EXISTS (
                 SELECT 1
                   FROM APPROVAL_LOGS
                  WHERE INVOICE_ID = l_invoice_id
                    AND ACTION_TYPE = 'SUBMITTED'
                    AND ACTED_BY = 'seed.requester'
             );

            INSERT INTO APPROVAL_LOGS (
                APPROVAL_LOG_ID, INVOICE_ID, APPROVAL_LEVEL, ACTION_TYPE, ACTED_BY, COMMENTS
            )
            SELECT APPROVAL_LOGS_SEQ.NEXTVAL, l_invoice_id, 1, 'APPROVED', 'seed.approver',
                   'Seed approval completed.'
              FROM DUAL
             WHERE NOT EXISTS (
                 SELECT 1
                   FROM APPROVAL_LOGS
                  WHERE INVOICE_ID = l_invoice_id
                    AND ACTION_TYPE = 'APPROVED'
                    AND ACTED_BY = 'seed.approver'
             );
        END IF;
    END LOOP;

    COMMIT;
END;
/

PROMPT Seed data complete. Expected counts: 50 vendors, 50 GL accounts, 50 invoices, 100 invoice items.
