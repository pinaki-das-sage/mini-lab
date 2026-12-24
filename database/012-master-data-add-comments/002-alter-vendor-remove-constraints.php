<?php
/**
 * Purpose: Updates vendor constraints for Sage Intacct compatibility.
 *
 * Changes:
 * 1. Removes the hardcoded payment term constraint.
 * 2. Removes the hardcoded vendor status constraint.
 * 3. Converts existing ON_HOLD vendors to ACTIVE_NON_POSTING.
 *
 * @copyright 2026 Sage Intacct Corporation, All Rights Reserved
 */

declare(strict_types=1);

return [
    'type' => 'schema',

    'up' => static function ($db): void {

        // Remove payment term restriction
        $db->execute(
            'ALTER TABLE VENDORS DROP CONSTRAINT CK_VENDORS_TERM'
        );

        // Remove vendor status restriction
        $db->execute(
            'ALTER TABLE VENDORS DROP CONSTRAINT CK_VENDORS_STATUS'
        );

        // Update existing ON_HOLD vendors
        $db->execute(
            "UPDATE VENDORS
             SET STATUS = 'ACTIVE_NON_POSTING'
             WHERE STATUS = 'ON_HOLD'"
        );

    },
];
