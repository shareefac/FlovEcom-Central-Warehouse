-- 0096_paypal_choice.sql — the PayPal choice (tracker CW-1177; docs/decisions.md PPF82, amending PPF12). The owner, CW chat 4 Dec 2026 17:48
-- "i think it should flag and i should choose it to not a business" and 18:02 "Yes, build it": CW keeps flagging a PayPal row it does not
-- understand ("needs a look"); for a row of MONEY GOING OUT WITH NO FEE that counts nothing today (look reason sign or unknown_code), a person
-- with the Expenses job chooses "Business cost" or "Not business" with a short note on Profit › PayPal to look at. Both mean: not a sale, do not
-- count it. The row is then not_counted (decided again through PaypalFees::decide(), which honours a live choice), the daily "PayPal rows that
-- need a look" message no longer counts it; "Open again" makes the choice void. PayPal saying something else about the payment later (another
-- amount, status, fee, currency, code or reference: money_sig) makes it void by itself and the row is flagged again; a row that stops being a
-- look makes it void too. paypal_txn's columns, ENUMs and CHECK do not change: a person never writes its place columns.
--
--  * paypal_txn_choice: one row per close, never deleted. live = the close stands; void = it was opened again (reopened), PayPal changed the
--    payment (changed) or the row is no longer a look (not_needed), with who (a person, or NULL for CW's own decision), the actor and when.
--    look_reason_at and money_sig are the row's reason and money facts at the close (sha256 of event code, status, currency, amount, fee
--    currency, fee, reference id and type: PaypalFees::moneySig; never PayPal's update time, never the forms' captures). live_row is generated:
--    the row's id while live, NULL once void, UNIQUE: at most ONE live choice per PayPal row. Nothing personal: the note is the person's own
--    words about the payment (at most 200 characters, no control or format characters); no payer, no name, no address, no e-mail.
--    Its rule (NULL-safe: every part is true or false, never unknown): live = every void column empty; void = why, who acted (a person, or
--    the job) and when; void_by (a person) exactly when a person opened it again ('reopened'). The page's "Closed by a person" list reads the
--    live ones by (state, made_at, id) and the nightly check PP7 by live_row: neither reads the void history.
--
-- HOW IT IS APPLIED (with the code, in one `install_cron.sh --migrate` run, writers stopped, as every migration): ONE statement,
--   CREATE TABLE IF NOT EXISTS paypal_txn_choice: a new, empty table; no existing table, column, key, rule or row is touched, nothing is deleted,
--   no setting is added. A second run does nothing. Its grants (src/Schema/Grants.php: rows added, and only state and the void columns updated;
--   never deleted) are converged by the same install run (Grants::apply), as for every new table.
-- WHAT A ROLLBACK OF THE RELEASE LEAVES BEHIND: the table and its rows. The release before never reads it. A row closed by a person is then a
-- not_counted row the release before re-decides as a look again at its next decision of it (a forms change, a re-read of its day, a parent
-- read): the daily message counts it again and the profit does not move (a closable row counts nothing either way). Switching the code forward
-- again makes every live choice stand again at the row's next decision, unless PayPal changed the payment meanwhile (then void: changed).

CREATE TABLE IF NOT EXISTS paypal_txn_choice (
  id              BIGINT UNSIGNED  NOT NULL AUTO_INCREMENT,
  txn_row         BIGINT UNSIGNED  NOT NULL COMMENT 'paypal_txn.id: the PayPal row the person closed',
  account         VARCHAR(32)      NOT NULL COMMENT 'the PayPal account of the row (its lock is taken for a close and an open again)',
  choice          ENUM('business_cost','not_business') NOT NULL COMMENT 'what the person chose: both mean not a sale, nothing counted',
  note            VARCHAR(200)     NULL COMMENT 'the person''s note (trimmed, at most 200 characters, no control characters); NULL: none',
  look_reason_at  VARCHAR(32)      NOT NULL COMMENT 'why the row needed a look when it was closed (sign or unknown_code): another reason later makes it void',
  money_sig       CHAR(64)         NOT NULL COMMENT 'sha256 of the row''s money facts at the close (PaypalFees::moneySig): other money later makes it void',
  state           ENUM('live','void') NOT NULL DEFAULT 'live' COMMENT 'live: the close stands; void: opened again, PayPal changed the payment, or no longer a look',
  void_reason     ENUM('reopened','changed','not_needed') NULL COMMENT 'void: a person opened it again; PayPal changed the payment or its reason; the row is no longer a look',
  made_by         INT UNSIGNED     NOT NULL COMMENT 'staff_user.id of the person who closed it',
  made_actor      VARCHAR(64)      NOT NULL COMMENT 'staff:<id>',
  made_at         DATETIME(6)      NOT NULL,
  void_by         INT UNSIGNED     NULL COMMENT 'reopened: staff_user.id of the person; NULL for CW''s own decision (changed, not_needed) and while live',
  void_actor      VARCHAR(64)      NULL COMMENT 'void: who (staff:<id>, or the job: system:paypal_fees)',
  void_at         DATETIME(6)      NULL,
  live_row        BIGINT UNSIGNED  GENERATED ALWAYS AS (IF(state = 'live', txn_row, NULL)) STORED COMMENT 'txn_row while live (UNIQUE: one live choice per row)',
  PRIMARY KEY (id),
  UNIQUE KEY uq_paypal_txn_choice_live (live_row),
  KEY ix_paypal_txn_choice_row (txn_row),
  KEY ix_paypal_txn_choice_state (state, made_at, id) COMMENT 'Profit > PayPal to look at, Closed by a person: the live ones, newest first (never the void history)',
  KEY ix_paypal_txn_choice_account (account, state, made_at),
  KEY ix_paypal_txn_choice_made_by (made_by),
  KEY ix_paypal_txn_choice_void_by (void_by),
  CONSTRAINT fk_paypal_txn_choice_txn FOREIGN KEY (txn_row) REFERENCES paypal_txn (id),
  CONSTRAINT fk_paypal_txn_choice_made_by FOREIGN KEY (made_by) REFERENCES staff_user (id),
  CONSTRAINT fk_paypal_txn_choice_void_by FOREIGN KEY (void_by) REFERENCES staff_user (id),
  CONSTRAINT ck_paypal_txn_choice_row CHECK (REGEXP_LIKE(account, '^[a-z][a-z0-9_]{0,31}$', 'c') AND look_reason_at IN ('sign', 'unknown_code')
    AND REGEXP_LIKE(money_sig, '^[0-9a-f]{64}$', 'c') AND (note IS NULL OR CHAR_LENGTH(note) BETWEEN 1 AND 200)
    AND IF(state = 'live', void_reason IS NULL AND void_by IS NULL AND void_actor IS NULL AND void_at IS NULL,
      void_reason IS NOT NULL AND void_actor IS NOT NULL AND void_at IS NOT NULL)
    AND (void_reason <=> 'reopened') = (void_by IS NOT NULL))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci
  COMMENT='a person''s close of a PayPal row that needs a look (docs/decisions.md PPF82): added, made void, never deleted; nothing personal';
