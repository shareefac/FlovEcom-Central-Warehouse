-- 0105_staff_chat.sql — CW-1271 (docs/decisions.md CH1-CH40): the staff chat, a floating widget on every CW page. The owner, CW chat 16 Dec 2026
-- ~09:5x UK: "i want you to add an internal chat for cw. so users can chat in between. a flaoting widget". His choices (asked one by one): one team
-- room for everyone plus private 1-to-1 chats; a private chat is seen only by its two people; text, photos and files (PDF, Excel and similar);
-- an unread number and a soft sound; messages and files deleted 12 months after they were sent; a person can edit or delete their own message
-- for 10 minutes; Salman (only the Profit "owner view" job) is in the chat; the words and files are stored plain ("No, keep plain").
--
--  * chat_conversation  the team room (one row, team_one = 1) and each pair's private chat (user_lo < user_hi, both staff ids). seq moves on at
--                       every send, edit and delete (a message's rev), last_no at every send (a message's number). Never removed.
--  * chat_message       one message: pub (32 random hex: the only id a page ever sees), its number and revision, who sent it, the page's key
--                       (client_key: one effect per send) and the keyed fingerprint of what was sent (request_fp), the text (body: '' once
--                       deleted), the people it mentions (staff ids). Removed 12 months after it was sent (CW\Chat\ChatRetention).
--  * chat_file          the one file of a message: token (32 random hex: the file's address), the names on disk (chat-<32 hex>, its thumbnail
--                       chat-<32 hex>-t), the person's file name (cleaned), the sniffed type, the size, sha256 of the bytes on disk. Goes with
--                       its message (ON DELETE CASCADE). No conversation id: a file is reached only through its message (H7).
--  * chat_read          each person's place in each chat: the highest number read, the unread counter and the "new private message or
--                       mention" counter (notify_seq: the sound). Kept in the write transactions, so a poll counts nothing.
--  * chat_upload        a file being stored, its bytes held against the folder's cap until its message is in (M14).
--  * chat_file_gone     names on disk still to unlink (a deleted or expired message's files; retried every night: H9), with their bytes (they
--                       still take room until they are gone: M16 of the final review).
--  * chat_ticket        a single-use download ticket of 60 seconds for one person and one file (the final review's H5: no file's own token is
--                       ever an address); only its sha256 is kept; old ones go in the nightly clean-up.
--  * six settings (chat.*), each with its config_change baseline (dev.md rule 5); chat.mode is off: nothing shows until it is switched on.
-- The 12 months and the 10 minutes are the owner's own choices: constants in the code (ChatPolicy::KEEP_MONTHS, EDIT_MINUTES), never settings.
-- Grants: the seven tables are the app login's SELECT, INSERT, UPDATE, DELETE (Grants::desired: none is append-only or never-deleted).
--
-- HOW IT IS APPLIED (with the code, in one `install_cron.sh --migrate` run, as every migration): CREATE TABLE IF NOT EXISTS for each table, then
-- guarded INSERTs (the team room, the settings, their baselines). No existing table is altered, nothing is rebuilt or locked; milliseconds. A
-- second run changes nothing.
-- WHAT A ROLLBACK OF THE RELEASE LEAVES BEHIND: the seven tables, the team row and the six settings. The release before never reads them, but it
-- refuses a schema holding a migration it has no file for, so the way back is the ROLLBACK build (branch staff-chat-rollback: the release
-- before + this file byte for byte), never the release before itself. The normal way back is chat.mode off (instant, keeps everything).

CREATE TABLE IF NOT EXISTS chat_conversation (
  id         INT UNSIGNED NOT NULL AUTO_INCREMENT,
  kind       ENUM('team','private') NOT NULL,
  user_lo    INT UNSIGNED NULL COMMENT 'private: the lower staff id of the two',
  user_hi    INT UNSIGNED NULL COMMENT 'private: the higher staff id of the two',
  team_one   TINYINT GENERATED ALWAYS AS (IF(kind = 'team', 1, NULL)) STORED COMMENT 'one team room',
  seq        BIGINT UNSIGNED NOT NULL DEFAULT 0 COMMENT '+1 on every send, edit and delete: the newest message revision',
  last_no    INT UNSIGNED NOT NULL DEFAULT 0 COMMENT '+1 on every send: the newest message number',
  created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  PRIMARY KEY (id),
  UNIQUE KEY uq_chat_conversation_team (team_one),
  UNIQUE KEY uq_chat_conversation_pair (user_lo, user_hi),
  KEY ix_chat_conversation_hi (user_hi),
  CONSTRAINT fk_chat_conversation_lo FOREIGN KEY (user_lo) REFERENCES staff_user (id),
  CONSTRAINT fk_chat_conversation_hi FOREIGN KEY (user_hi) REFERENCES staff_user (id),
  CONSTRAINT ck_chat_conversation_kind CHECK (kind = 'team' AND user_lo IS NULL AND user_hi IS NULL
    OR kind = 'private' AND user_lo IS NOT NULL AND user_hi IS NOT NULL AND user_lo < user_hi)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci
  COMMENT='the staff chat: the team room and each pair''s private chat (0105, CW\\Chat)';

CREATE TABLE IF NOT EXISTS chat_message (
  id              BIGINT UNSIGNED NOT NULL AUTO_INCREMENT COMMENT 'never leaves the server',
  pub             CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL COMMENT 'random: the only id a page sees',
  conversation_id INT UNSIGNED NOT NULL,
  msg_no          INT UNSIGNED NOT NULL COMMENT '1, 2, 3 .. in its conversation',
  rev             BIGINT UNSIGNED NOT NULL COMMENT 'the conversation''s seq when it was sent, edited or deleted',
  sender_id       INT UNSIGNED NOT NULL,
  client_key      CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL COMMENT 'the page''s key: one message per key',
  request_fp      BINARY(32) NOT NULL COMMENT 'keyed fingerprint of the conversation, the text and the file as sent',
  body            BLOB NOT NULL COMMENT 'the text (UTF-8); empty once deleted',
  mentions        JSON NULL COMMENT 'the staff ids the text mentions (team room)',
  created_at      DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  edited_at       DATETIME(6) NULL,
  deleted_at      DATETIME(6) NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_chat_message_pub (pub),
  UNIQUE KEY uq_chat_message_no (conversation_id, msg_no),
  UNIQUE KEY uq_chat_message_rev (conversation_id, rev),
  UNIQUE KEY uq_chat_message_key (sender_id, client_key),
  KEY ix_chat_message_sender_at (sender_id, created_at),
  KEY ix_chat_message_created (created_at),
  CONSTRAINT fk_chat_message_conversation FOREIGN KEY (conversation_id) REFERENCES chat_conversation (id),
  CONSTRAINT fk_chat_message_sender FOREIGN KEY (sender_id) REFERENCES staff_user (id),
  CONSTRAINT ck_chat_message_ids CHECK (REGEXP_LIKE(pub, '^[0-9a-f]{32}$', 'c') AND REGEXP_LIKE(client_key, '^[0-9a-f]{32}$', 'c')),
  CONSTRAINT ck_chat_message_deleted CHECK (deleted_at IS NULL OR body = '' AND mentions IS NULL)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci
  COMMENT='the staff chat''s messages; removed 12 months after they were sent (0105, CW\\Chat\\ChatRetention)';

CREATE TABLE IF NOT EXISTS chat_file (
  id           BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  message_id   BIGINT UNSIGNED NOT NULL,
  token        CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL COMMENT 'random: the file''s address',
  stored_as    VARCHAR(48) CHARACTER SET ascii COLLATE ascii_bin NOT NULL COMMENT 'chat-<32 hex> in the chat folder',
  thumb_as     VARCHAR(48) CHARACTER SET ascii COLLATE ascii_bin NULL COMMENT 'chat-<32 hex>-t: a photo''s thumbnail',
  name         BLOB NOT NULL COMMENT 'the person''s file name, cleaned (UTF-8)',
  mime         VARCHAR(100) CHARACTER SET ascii COLLATE ascii_bin NOT NULL COMMENT 'sniffed from the bytes',
  kind         ENUM('photo','file') NOT NULL,
  size_bytes   INT UNSIGNED NOT NULL,
  sha256       BINARY(32) NOT NULL COMMENT 'of the bytes on disk',
  thumb_bytes  INT UNSIGNED NULL,
  thumb_sha256 BINARY(32) NULL,
  created_at   DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  PRIMARY KEY (id),
  UNIQUE KEY uq_chat_file_message (message_id),
  UNIQUE KEY uq_chat_file_token (token),
  UNIQUE KEY uq_chat_file_stored (stored_as),
  UNIQUE KEY uq_chat_file_thumb (thumb_as),
  CONSTRAINT fk_chat_file_message FOREIGN KEY (message_id) REFERENCES chat_message (id) ON DELETE CASCADE,
  CONSTRAINT ck_chat_file_names CHECK (REGEXP_LIKE(token, '^[0-9a-f]{32}$', 'c') AND REGEXP_LIKE(stored_as, '^chat-[0-9a-f]{32}$', 'c')
    AND (thumb_as IS NULL OR REGEXP_LIKE(thumb_as, '^chat-[0-9a-f]{32}-t$', 'c'))),
  CONSTRAINT ck_chat_file_thumb CHECK ((thumb_as IS NULL) = (thumb_sha256 IS NULL) AND (thumb_as IS NULL) = (thumb_bytes IS NULL))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci
  COMMENT='the one file of a chat message (0105, CW\\Chat\\ChatFiles); goes with its message';

CREATE TABLE IF NOT EXISTS chat_read (
  staff_user_id   INT UNSIGNED NOT NULL,
  conversation_id INT UNSIGNED NOT NULL,
  last_read_no    INT UNSIGNED NOT NULL DEFAULT 0,
  unread          INT UNSIGNED NOT NULL DEFAULT 0,
  notify_seq      BIGINT UNSIGNED NOT NULL DEFAULT 0 COMMENT '+1 on a NEW private message to this person or a NEW team message mentioning them',
  updated_at      DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  PRIMARY KEY (staff_user_id, conversation_id),
  KEY ix_chat_read_conversation (conversation_id),
  CONSTRAINT fk_chat_read_staff FOREIGN KEY (staff_user_id) REFERENCES staff_user (id),
  CONSTRAINT fk_chat_read_conversation FOREIGN KEY (conversation_id) REFERENCES chat_conversation (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci
  COMMENT='each person''s place in each chat (0105, CW\\Chat\\ChatStore)';

CREATE TABLE IF NOT EXISTS chat_upload (
  id            BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  staff_user_id INT UNSIGNED NOT NULL,
  bytes         BIGINT UNSIGNED NOT NULL,
  made_at       DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  PRIMARY KEY (id),
  KEY ix_chat_upload_made (made_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci
  COMMENT='a chat file being stored: its bytes held against chat.files_max_mb until its message is in (0105)';

CREATE TABLE IF NOT EXISTS chat_file_gone (
  stored_as VARCHAR(48) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  bytes     BIGINT UNSIGNED NOT NULL DEFAULT 0 COMMENT 'its size: it counts against chat.files_max_mb until it is unlinked',
  queued_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  tries     SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  PRIMARY KEY (stored_as),
  CONSTRAINT ck_chat_file_gone_name CHECK (REGEXP_LIKE(stored_as, '^chat-[0-9a-f]{32}(-t)?$', 'c'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci
  COMMENT='chat files still to unlink from the chat folder (0105; retried every night)';

CREATE TABLE IF NOT EXISTS chat_ticket (
  ticket_hash   BINARY(32) NOT NULL COMMENT 'sha256 of the ticket: the ticket itself is never kept',
  staff_user_id INT UNSIGNED NOT NULL COMMENT 'the one person it serves',
  file_token    CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL COMMENT 'the file (checked again when it is served)',
  thumb         TINYINT(1) NOT NULL DEFAULT 0 COMMENT '1: the thumbnail',
  expires_at    DATETIME(6) NOT NULL,
  used_at       DATETIME(6) NULL,
  created_at    DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  PRIMARY KEY (ticket_hash),
  KEY ix_chat_ticket_created (created_at),
  CONSTRAINT fk_chat_ticket_staff FOREIGN KEY (staff_user_id) REFERENCES staff_user (id),
  CONSTRAINT ck_chat_ticket CHECK (REGEXP_LIKE(file_token, '^[0-9a-f]{32}$', 'c') AND thumb IN (0, 1))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci
  COMMENT='single-use download tickets of the staff chat, 60 seconds each (0105; the final review H5)';

INSERT INTO chat_conversation (kind, created_at) VALUES ('team', NOW(6)) ON DUPLICATE KEY UPDATE kind = kind;

INSERT INTO app_setting (setting_key, value_type, value_json, provisional, decision, description) VALUES
 ('chat.mode','string','"off"',1,'CH3','Staff chat: off (no chat bubble, every chat address refuses) or on'),
 ('chat.max_chars','int','2000',1,'CH3','Staff chat: the longest message in characters (200 to 4000)'),
 ('chat.poll_seconds','int','15',1,'CH3','Staff chat: seconds between two checks for new messages while the chat panel is shut (5 to 60)'),
 ('chat.open_seconds','int','4',1,'CH3','Staff chat: seconds between two checks while a chat is open (2 to 15)'),
 ('chat.hidden_seconds','int','60',1,'CH3','Staff chat: seconds between two checks while the page is hidden or the person is away (15 to 300)'),
 ('chat.files_max_mb','int','5000',1,'CH3','Staff chat: the most the chat''s photos and files may take on the server, in MB (100 to 50000)')
 ON DUPLICATE KEY UPDATE setting_key = setting_key;

INSERT INTO config_change (subject_type, subject_key, version, action, state, actor)
  SELECT 'setting', s.setting_key, 1, 'baseline', JSON_OBJECT('value', CAST(s.value_json AS CHAR), 'provisional', s.provisional), 'system:migrate'
  FROM app_setting s WHERE s.setting_key IN ('chat.mode', 'chat.max_chars', 'chat.poll_seconds', 'chat.open_seconds', 'chat.hidden_seconds', 'chat.files_max_mb')
    AND NOT EXISTS (SELECT 1 FROM config_change c WHERE c.subject_type = 'setting' AND c.subject_key = s.setting_key);
