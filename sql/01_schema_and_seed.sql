USE ckapsave_db;

-- 1. MULTI-COOPERATIVE TABLE (Supports Create Coop -> Admin & Join via Code -> Member)
CREATE TABLE IF NOT EXISTS Cooperatives (
    coop_id INT AUTO_INCREMENT PRIMARY KEY,
    coop_name VARCHAR(100) NOT NULL,
    join_code VARCHAR(10) NOT NULL UNIQUE,
    created_by INT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB;

-- Seed default cooperative for the 30 sample members
INSERT INTO Cooperatives (coop_id, coop_name, join_code, created_by)
VALUES (1, 'Novaliches Community Coop', 'CKAP26', 31)
ON DUPLICATE KEY UPDATE coop_name = VALUES(coop_name);

-- 2. ADD coop_id TO CORE TABLES FOR STRICT TENANT ISOLATION
ALTER TABLE Members
    ADD COLUMN coop_id INT NOT NULL DEFAULT 1 AFTER member_id,
    ADD CONSTRAINT fk_members_coop FOREIGN KEY (coop_id) REFERENCES Cooperatives(coop_id);

ALTER TABLE Users
    ADD COLUMN coop_id INT NULL AFTER user_id,
    MODIFY COLUMN role ENUM('Member','Admin','Staff','Loan Officer','Teller','Auditor') NOT NULL DEFAULT 'Member',
    ADD CONSTRAINT fk_users_coop FOREIGN KEY (coop_id) REFERENCES Cooperatives(coop_id);

ALTER TABLE Savings_Accounts
    ADD COLUMN coop_id INT NOT NULL DEFAULT 1 AFTER savings_id,
    ADD CONSTRAINT fk_savings_coop FOREIGN KEY (coop_id) REFERENCES Cooperatives(coop_id);

ALTER TABLE Loans
    ADD COLUMN coop_id INT NOT NULL DEFAULT 1 AFTER loan_id,
    ADD CONSTRAINT fk_loans_coop FOREIGN KEY (coop_id) REFERENCES Cooperatives(coop_id);

ALTER TABLE Transaction_Logs
    ADD COLUMN coop_id INT NOT NULL DEFAULT 1 AFTER transaction_id,
    ADD CONSTRAINT fk_logs_coop FOREIGN KEY (coop_id) REFERENCES Cooperatives(coop_id);

-- Link all 32 seeded users to Coop 1 and set working bcrypt password ('password123')
UPDATE Users
SET coop_id = 1,
    password = '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2.uheWG/igi'
WHERE password = 'REPLACE_WITH_HASH';

-- 3. VIEW: vw_loan_balance (Problem Statement 6)
CREATE OR REPLACE VIEW vw_loan_balance AS
SELECT
    l.coop_id,
    l.loan_id,
    l.member_id,
    CONCAT(m.first_name, ' ', m.last_name) AS member_name,
    l.loan_type,
    l.loan_status,
    l.principal_amount,
    SUM(rs.principal_due + rs.interest_due) AS total_payable,
    SUM(rs.amount_paid) AS total_paid,
    SUM(rs.principal_due + rs.interest_due - rs.amount_paid) AS outstanding_balance,
    COUNT(*) AS total_installments,
    SUM(CASE WHEN rs.payment_status = 'Paid' THEN 1 ELSE 0 END) AS installments_paid,
    SUM(CASE WHEN rs.payment_status = 'Overdue' THEN 1 ELSE 0 END) AS overdue_installments,
    SUM(CASE WHEN rs.payment_status = 'Overdue'
             THEN (rs.principal_due + rs.interest_due - rs.amount_paid)
             ELSE 0 END) AS overdue_amount,
    MIN(CASE WHEN rs.payment_status <> 'Paid' THEN rs.due_date END) AS oldest_unsettled_due_date
FROM Loans l
JOIN Members m ON m.member_id = l.member_id
JOIN Repayment_Schedules rs ON rs.loan_id = l.loan_id
GROUP BY l.coop_id, l.loan_id, l.member_id, member_name, l.loan_type, l.loan_status, l.principal_amount;

-- 4. TRIGGERS & STORED PROCEDURE
DROP TRIGGER IF EXISTS trg_member_age;
DROP TRIGGER IF EXISTS trg_loan_eligibility;
DROP TRIGGER IF EXISTS trg_logs_block_delete;
DROP TRIGGER IF EXISTS trg_logs_block_update;
DROP PROCEDURE IF EXISTS sp_withdraw_savings;

DELIMITER $$

-- Enforce 18+ age rule on member registration
CREATE TRIGGER trg_member_age
BEFORE INSERT ON Members
FOR EACH ROW
BEGIN
    IF TIMESTAMPDIFF(YEAR, NEW.birth_date, CURDATE()) < 18 THEN
        SIGNAL SQLSTATE '45000'
            SET MESSAGE_TEXT = 'Member must be at least 18 years old.';
    END IF;
END$$

-- Problem Statement 5: Auto-screen Loan Applications
CREATE TRIGGER trg_loan_eligibility
BEFORE INSERT ON Loans
FOR EACH ROW
BEGIN
    DECLARE v_member_status VARCHAR(20);
    DECLARE v_delinquent INT DEFAULT 0;
    DECLARE v_available DECIMAL(12,2) DEFAULT 0.00;

    SELECT membership_status INTO v_member_status
    FROM Members
    WHERE member_id = NEW.member_id;

    IF v_member_status <> 'Active' THEN
        SET NEW.loan_status = 'Rejected';
    END IF;

    SELECT COUNT(*) INTO v_delinquent
    FROM Loans
    WHERE member_id = NEW.member_id AND loan_status = 'Delinquent';

    IF v_delinquent > 0 THEN
        SET NEW.loan_status = 'Rejected';
    END IF;

    SELECT (balance - held_amount) INTO v_available
    FROM Savings_Accounts
    WHERE savings_id = NEW.savings_id;

    IF NEW.principal_amount > (3 * v_available) THEN
        SET NEW.loan_status = 'Rejected';
    END IF;
END$$

-- Business Rule 9: Insert-only immutable Transaction_Logs
CREATE TRIGGER trg_logs_block_delete
BEFORE DELETE ON Transaction_Logs
FOR EACH ROW
BEGIN
    SIGNAL SQLSTATE '45000'
        SET MESSAGE_TEXT = 'Transaction_Logs is insert-only: DELETE is prohibited.';
END$$

CREATE TRIGGER trg_logs_block_update
BEFORE UPDATE ON Transaction_Logs
FOR EACH ROW
BEGIN
    SIGNAL SQLSTATE '45000'
        SET MESSAGE_TEXT = 'Transaction_Logs is insert-only: UPDATE is prohibited.';
END$$

-- Problem Statement 4: Stored Procedure for Protected Savings Withdrawal
CREATE PROCEDURE sp_withdraw_savings(
    IN p_savings_id INT,
    IN p_amount DECIMAL(12,2),
    IN p_recorded_by INT,
    IN p_reference_no VARCHAR(30)
)
BEGIN
    DECLARE v_balance DECIMAL(12,2);
    DECLARE v_held DECIMAL(12,2);
    DECLARE v_status VARCHAR(20);
    DECLARE v_coop_id INT;

    START TRANSACTION;

    SELECT balance, held_amount, account_status, coop_id
    INTO v_balance, v_held, v_status, v_coop_id
    FROM Savings_Accounts
    WHERE savings_id = p_savings_id
    FOR UPDATE;

    IF v_status IS NULL THEN
        ROLLBACK;
        SELECT 'error' AS status, 'Savings account not found' AS message;
    ELSEIF p_amount <= 0 THEN
        ROLLBACK;
        SELECT 'error' AS status, 'Withdrawal amount must be greater than zero' AS message;
    ELSEIF v_status <> 'Active' THEN
        ROLLBACK;
        SELECT 'error' AS status, 'Savings account is not Active' AS message;
    ELSEIF p_amount > (v_balance - v_held) THEN
        ROLLBACK;
        SELECT 'error' AS status, 'Withdrawal exceeds available savings (held collateral is locked)' AS message;
    ELSE
        UPDATE Savings_Accounts
        SET balance = balance - p_amount
        WHERE savings_id = p_savings_id;

        INSERT INTO Transaction_Logs
            (coop_id, reference_no, transaction_type, savings_id, loan_id, schedule_id, amount, recorded_by, remarks)
        VALUES
            (v_coop_id, p_reference_no, 'Withdrawal', p_savings_id, NULL, NULL, p_amount, p_recorded_by, 'Savings withdrawal');

        COMMIT;
        SELECT 'success' AS status, p_savings_id AS savings_id, p_amount AS withdrawn_amount, 'Withdrawal successful' AS message;
    END IF;
END$$

DELIMITER ;