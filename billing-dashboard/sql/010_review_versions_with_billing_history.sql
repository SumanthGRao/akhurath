-- Flag duplicate uploads for review even when an earlier version already has
-- invoice/payment activity. Only untouched rows are review candidates.
-- Existing billed rows remain unchanged and are shown as locked history.

UPDATE final_delivery_billing AS candidate
JOIN (
  SELECT DISTINCT task_code
  FROM final_delivery_billing
  WHERE version_review_status IN ('selected', 'pending')
  GROUP BY task_code
  HAVING COUNT(*) > 1
) AS duplicates ON duplicates.task_code = candidate.task_code
SET candidate.version_review_status = 'pending'
WHERE candidate.version_review_status = 'selected'
  AND candidate.invoice_status = 'pending'
  AND candidate.payment_status = 'unpaid'
  AND candidate.source_invoice_id IS NULL
  AND candidate.delivery_status = 'awaiting_payment';

DROP TRIGGER IF EXISTS billing_review_duplicate_version_before_insert;
DELIMITER //
CREATE TRIGGER billing_review_duplicate_version_before_insert
BEFORE INSERT ON final_delivery_billing
FOR EACH ROW
BEGIN
  IF EXISTS (
    SELECT 1
    FROM final_delivery_billing AS prior
    WHERE prior.task_code = NEW.task_code
      AND prior.version_review_status <> 'discarded'
  ) THEN
    SET NEW.version_review_status = 'pending';
  END IF;
END//
DELIMITER ;
