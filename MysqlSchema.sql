-- CommunityEx schema 21 for MySQL 8.4 and MariaDB 11.4.
-- Each statement is executed separately by the installer, including compound triggers.
-- Keep private content, account credentials and payment configuration out of this file.
CREATE TABLE `settings` (
    `name` VARCHAR(512) NOT NULL,
    `value` LONGTEXT NOT NULL,
    PRIMARY KEY (`name`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin ROW_FORMAT=DYNAMIC;

-- cx-statement
CREATE TABLE `users` (
    `id` BIGINT AUTO_INCREMENT NOT NULL,
    `name` VARCHAR(512) NOT NULL,
    `email` VARCHAR(320),
    `password` VARCHAR(255),
    `role` VARCHAR(24) NOT NULL DEFAULT 'member',
    `blocked` BIGINT NOT NULL DEFAULT 0,
    `listed` BIGINT NOT NULL DEFAULT 1,
    `joined` BIGINT NOT NULL,
    `seen` BIGINT NOT NULL DEFAULT 0,
    `last_login` BIGINT NOT NULL DEFAULT 0,
    `bio` LONGTEXT NOT NULL DEFAULT (''),
    `reputation` BIGINT NOT NULL DEFAULT 0,
    `version` BIGINT NOT NULL DEFAULT 1,
    `public_stats` BIGINT NOT NULL DEFAULT 1,
    -- Match the ASCII-only case folding of forum identities without merging accented names.
    `cx_name` VARBINARY(2048) GENERATED ALWAYS AS (
        REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(`name`, 'A', 'a'), 'B', 'b'), 'C', 'c'), 'D', 'd'), 'E', 'e'), 'F', 'f'), 'G', 'g'), 'H', 'h'), 'I', 'i'), 'J', 'j'), 'K', 'k'), 'L', 'l'), 'M', 'm'), 'N', 'n'), 'O', 'o'), 'P', 'p'), 'Q', 'q'), 'R', 'r'), 'S', 's'), 'T', 't'), 'U', 'u'), 'V', 'v'), 'W', 'w'), 'X', 'x'), 'Y', 'y'), 'Z', 'z')
    ) VIRTUAL INVISIBLE,
    `cx_email` VARBINARY(1280) GENERATED ALWAYS AS (
        REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(`email`, 'A', 'a'), 'B', 'b'), 'C', 'c'), 'D', 'd'), 'E', 'e'), 'F', 'f'), 'G', 'g'), 'H', 'h'), 'I', 'i'), 'J', 'j'), 'K', 'k'), 'L', 'l'), 'M', 'm'), 'N', 'n'), 'O', 'o'), 'P', 'p'), 'Q', 'q'), 'R', 'r'), 'S', 's'), 'T', 't'), 'U', 'u'), 'V', 'v'), 'W', 'w'), 'X', 'x'), 'Y', 'y'), 'Z', 'z')
    ) VIRTUAL INVISIBLE,
    PRIMARY KEY (`id`),
    UNIQUE KEY `unique_name` (`cx_name`),
    UNIQUE KEY `unique_email` (`cx_email`),
    KEY `last_seen` (`listed`, `blocked`, `name`),
    KEY `listed_members` (`listed`, `blocked`, `joined` DESC, `id` DESC),
    KEY `users_public_stats` (`listed`, `blocked`, `public_stats`, `joined` DESC, `id` DESC),
    CHECK (`role` IN ('admin','moderator','member')),
    CHECK (`public_stats` IN (0,1))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin ROW_FORMAT=DYNAMIC;

-- cx-statement
CREATE TABLE `teams` (
    `id` BIGINT AUTO_INCREMENT NOT NULL,
    `name` LONGTEXT NOT NULL,
    PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin ROW_FORMAT=DYNAMIC;

-- cx-statement
CREATE TABLE `membership` (
    `user` BIGINT NOT NULL,
    `team` BIGINT NOT NULL,
    `main` BIGINT DEFAULT 0,
    PRIMARY KEY (`user`, `team`),
    FOREIGN KEY (`user`) REFERENCES `users` (`id`),
    FOREIGN KEY (`team`) REFERENCES `teams` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin ROW_FORMAT=DYNAMIC;

-- cx-statement
CREATE TABLE `boards` (
    `id` BIGINT AUTO_INCREMENT NOT NULL,
    `parent` BIGINT,
    `name` LONGTEXT NOT NULL,
    `description` LONGTEXT NOT NULL DEFAULT (''),
    `kind` LONGTEXT NOT NULL DEFAULT ('discussions'),
    `icon` LONGTEXT NOT NULL DEFAULT ('chat'),
    `position` BIGINT NOT NULL DEFAULT 0,
    `access` LONGTEXT NOT NULL DEFAULT ('admin'),
    `readonly` BIGINT NOT NULL DEFAULT 0,
    `destination` LONGTEXT,
    PRIMARY KEY (`id`),
    CHECK (`access` IN ('public','members','groups','admin')),
    FOREIGN KEY (`parent`) REFERENCES `boards` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin ROW_FORMAT=DYNAMIC;

-- cx-statement
CREATE TABLE `grants` (
    `board` BIGINT NOT NULL,
    `team` BIGINT NOT NULL,
    PRIMARY KEY (`board`, `team`),
    FOREIGN KEY (`board`) REFERENCES `boards` (`id`),
    FOREIGN KEY (`team`) REFERENCES `teams` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin ROW_FORMAT=DYNAMIC;

-- cx-statement
CREATE TABLE `topics` (
    `id` BIGINT AUTO_INCREMENT NOT NULL,
    `board` BIGINT NOT NULL,
    `author` BIGINT,
    `guest` LONGTEXT,
    `title` LONGTEXT NOT NULL,
    `created` BIGINT NOT NULL,
    `updated` BIGINT NOT NULL,
    `views` BIGINT NOT NULL DEFAULT 0,
    `locked` BIGINT NOT NULL DEFAULT 0,
    `pinned` BIGINT NOT NULL DEFAULT 0,
    `hidden` BIGINT NOT NULL DEFAULT 0,
    `featured` BIGINT NOT NULL DEFAULT 0,
    `archived` BIGINT NOT NULL DEFAULT 0,
    `answer` BIGINT,
    `poll` LONGTEXT,
    `tags` LONGTEXT NOT NULL DEFAULT (''),
    `lock_at` BIGINT NOT NULL DEFAULT 0,
    PRIMARY KEY (`id`),
    KEY `board_time` (`board`, `hidden`, `pinned` DESC, `updated` DESC, `id` DESC),
    KEY `board_activity` (`board`, `hidden`, `updated` DESC, `id` DESC),
    KEY `latest` (`updated` DESC),
    FOREIGN KEY (`board`) REFERENCES `boards` (`id`),
    FOREIGN KEY (`author`) REFERENCES `users` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin ROW_FORMAT=DYNAMIC;

-- cx-statement
CREATE TABLE `posts` (
    `id` BIGINT AUTO_INCREMENT NOT NULL,
    `topic` BIGINT NOT NULL,
    `author` BIGINT,
    `guest` LONGTEXT,
    `body` LONGTEXT NOT NULL,
    `created` BIGINT NOT NULL,
    `edited` BIGINT,
    `hidden` BIGINT NOT NULL DEFAULT 0,
    PRIMARY KEY (`id`),
    KEY `thread` (`topic`, `hidden`, `created`, `id`),
    KEY `contributions` (`author`, `created` DESC),
    FOREIGN KEY (`topic`) REFERENCES `topics` (`id`),
    FOREIGN KEY (`author`) REFERENCES `users` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin ROW_FORMAT=DYNAMIC;

-- cx-statement
CREATE TABLE `collections` (
    `id` BIGINT AUTO_INCREMENT NOT NULL,
    `name` LONGTEXT NOT NULL,
    `description` LONGTEXT NOT NULL DEFAULT (''),
    `parent` BIGINT,
    `access` LONGTEXT NOT NULL DEFAULT ('admin'),
    PRIMARY KEY (`id`),
    CHECK (`access` IN ('admin','members','public')),
    FOREIGN KEY (`parent`) REFERENCES `collections` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin ROW_FORMAT=DYNAMIC;

-- cx-statement
CREATE TABLE `downloads` (
    `id` BIGINT AUTO_INCREMENT NOT NULL,
    `collection` BIGINT NOT NULL,
    `title` LONGTEXT NOT NULL,
    `description` LONGTEXT NOT NULL,
    `author` BIGINT,
    `version` LONGTEXT,
    `created` BIGINT NOT NULL,
    `updated` BIGINT NOT NULL,
    `hidden` BIGINT NOT NULL DEFAULT 0,
    `hits` BIGINT NOT NULL DEFAULT 0,
    `views` BIGINT NOT NULL DEFAULT 0,
    `topic` BIGINT,
    `paid` BIGINT NOT NULL DEFAULT 0,
    PRIMARY KEY (`id`),
    KEY `catalog` (`collection`, `hidden`, `updated` DESC),
    KEY `download_ranking` (`hidden`, `paid`, `hits` DESC, `id`),
    FOREIGN KEY (`collection`) REFERENCES `collections` (`id`),
    FOREIGN KEY (`author`) REFERENCES `users` (`id`),
    FOREIGN KEY (`topic`) REFERENCES `topics` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin ROW_FORMAT=DYNAMIC;

-- cx-statement
CREATE TABLE `objects` (
    `digest` VARCHAR(64) NOT NULL,
    `bytes` BIGINT NOT NULL,
    PRIMARY KEY (`digest`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin ROW_FORMAT=DYNAMIC;

-- cx-statement
CREATE TABLE `chunks` (
    `digest` VARCHAR(64) NOT NULL,
    `seq` BIGINT NOT NULL,
    `content` LONGBLOB NOT NULL,
    PRIMARY KEY (`digest`, `seq`),
    FOREIGN KEY (`digest`) REFERENCES `objects` (`digest`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin ROW_FORMAT=DYNAMIC;

-- cx-statement
CREATE TABLE `threads` (
    `id` BIGINT AUTO_INCREMENT NOT NULL,
    `title` LONGTEXT NOT NULL,
    `updated` BIGINT NOT NULL,
    PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin ROW_FORMAT=DYNAMIC;

-- cx-statement
CREATE TABLE `messages` (
    `id` BIGINT AUTO_INCREMENT NOT NULL,
    `thread` BIGINT,
    `author` BIGINT,
    `body` LONGTEXT NOT NULL,
    `created` BIGINT NOT NULL,
    PRIMARY KEY (`id`),
    KEY `dm_order` (`thread`, `created`, `id`),
    KEY `recent_messages_by_author` (`author`, `created`),
    FOREIGN KEY (`thread`) REFERENCES `threads` (`id`),
    FOREIGN KEY (`author`) REFERENCES `users` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin ROW_FORMAT=DYNAMIC;

-- cx-statement
CREATE TABLE `files` (
    `id` BIGINT AUTO_INCREMENT NOT NULL,
    `post` BIGINT,
    `message` BIGINT,
    `download` BIGINT,
    `avatar` BIGINT,
    `name` LONGTEXT NOT NULL,
    `bytes` BIGINT NOT NULL,
    `digest` VARCHAR(64),
    PRIMARY KEY (`id`),
    KEY `post_files` (`post`),
    KEY `message_files` (`message`),
    KEY `download_files` (`download`),
    KEY `avatar_files` (`avatar`),
    KEY `profile_object_owners` (`digest`),
    CHECK ((`post` IS NOT NULL)+(`message` IS NOT NULL)+(`download` IS NOT NULL)+(`avatar` IS NOT NULL)=1),
    FOREIGN KEY (`post`) REFERENCES `posts` (`id`),
    FOREIGN KEY (`message`) REFERENCES `messages` (`id`),
    FOREIGN KEY (`download`) REFERENCES `downloads` (`id`),
    FOREIGN KEY (`avatar`) REFERENCES `users` (`id`),
    FOREIGN KEY (`digest`) REFERENCES `objects` (`digest`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin ROW_FORMAT=DYNAMIC;

-- cx-statement
CREATE TABLE `media` (
    `file` BIGINT NOT NULL,
    `root` VARCHAR(64) NOT NULL,
    `relative_path` LONGTEXT NOT NULL,
    `expected` BIGINT NOT NULL,
    `state` LONGTEXT NOT NULL DEFAULT ('pending'),
    `sha256` LONGTEXT,
    PRIMARY KEY (`file`),
    KEY `media_root` (`root`, `relative_path`(512)),
    FOREIGN KEY (`file`) REFERENCES `files` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin ROW_FORMAT=DYNAMIC;

-- cx-statement
CREATE TABLE `board_follows` (
    `board` BIGINT NOT NULL,
    `user` BIGINT NOT NULL,
    PRIMARY KEY (`board`, `user`),
    FOREIGN KEY (`board`) REFERENCES `boards` (`id`),
    FOREIGN KEY (`user`) REFERENCES `users` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin ROW_FORMAT=DYNAMIC;

-- cx-statement
CREATE TABLE `source_acl` (
    `board` BIGINT NOT NULL,
    `visible` LONGTEXT,
    `readable` LONGTEXT,
    `topics` LONGTEXT,
    `replies` LONGTEXT,
    `restricted` BIGINT NOT NULL DEFAULT 1,
    PRIMARY KEY (`board`),
    FOREIGN KEY (`board`) REFERENCES `boards` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin ROW_FORMAT=DYNAMIC;

-- cx-statement
CREATE TABLE `reactions` (
    `post` BIGINT NOT NULL,
    `user` BIGINT NOT NULL,
    `label` LONGTEXT NOT NULL,
    PRIMARY KEY (`post`, `user`),
    FOREIGN KEY (`post`) REFERENCES `posts` (`id`),
    FOREIGN KEY (`user`) REFERENCES `users` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin ROW_FORMAT=DYNAMIC;

-- cx-statement
CREATE TABLE `follows` (
    `topic` BIGINT NOT NULL,
    `user` BIGINT NOT NULL,
    PRIMARY KEY (`topic`, `user`),
    FOREIGN KEY (`topic`) REFERENCES `topics` (`id`),
    FOREIGN KEY (`user`) REFERENCES `users` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin ROW_FORMAT=DYNAMIC;

-- cx-statement
CREATE TABLE `bookmarks` (
    `topic` BIGINT NOT NULL,
    `user` BIGINT NOT NULL,
    PRIMARY KEY (`topic`, `user`),
    FOREIGN KEY (`topic`) REFERENCES `topics` (`id`),
    FOREIGN KEY (`user`) REFERENCES `users` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin ROW_FORMAT=DYNAMIC;

-- cx-statement
CREATE TABLE `reads` (
    `topic` BIGINT NOT NULL,
    `user` BIGINT NOT NULL,
    `last_post` BIGINT NOT NULL,
    PRIMARY KEY (`topic`, `user`),
    FOREIGN KEY (`topic`) REFERENCES `topics` (`id`),
    FOREIGN KEY (`user`) REFERENCES `users` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin ROW_FORMAT=DYNAMIC;

-- cx-statement
CREATE TABLE `alerts` (
    `id` BIGINT AUTO_INCREMENT NOT NULL,
    `user` BIGINT,
    `post` BIGINT,
    `seen` BIGINT DEFAULT 0,
    PRIMARY KEY (`id`),
    KEY `inbox` (`user`, `seen`),
    FOREIGN KEY (`user`) REFERENCES `users` (`id`),
    FOREIGN KEY (`post`) REFERENCES `posts` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin ROW_FORMAT=DYNAMIC;

-- cx-statement
CREATE TABLE `flags` (
    `post` BIGINT NOT NULL,
    `user` BIGINT NOT NULL,
    `reason` LONGTEXT NOT NULL,
    `closed` BIGINT DEFAULT 0,
    PRIMARY KEY (`post`, `user`),
    FOREIGN KEY (`post`) REFERENCES `posts` (`id`),
    FOREIGN KEY (`user`) REFERENCES `users` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin ROW_FORMAT=DYNAMIC;

-- cx-statement
CREATE TABLE `participants` (
    `thread` BIGINT NOT NULL,
    `user` BIGINT NOT NULL,
    `seen` BIGINT DEFAULT 0,
    PRIMARY KEY (`thread`, `user`),
    FOREIGN KEY (`thread`) REFERENCES `threads` (`id`),
    FOREIGN KEY (`user`) REFERENCES `users` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin ROW_FORMAT=DYNAMIC;

-- cx-statement
CREATE TABLE `limits` (
    `bucket` VARCHAR(512) NOT NULL,
    `hits` BIGINT NOT NULL,
    `expires` BIGINT NOT NULL,
    PRIMARY KEY (`bucket`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin ROW_FORMAT=DYNAMIC;

-- cx-statement
CREATE TABLE `history` (
    `dataset` VARCHAR(192) NOT NULL,
    `item` VARCHAR(512) NOT NULL,
    `metadata` LONGTEXT NOT NULL,
    PRIMARY KEY (`dataset`, `item`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin ROW_FORMAT=DYNAMIC;

-- cx-statement
CREATE TABLE `legacy` (
    `kind` VARCHAR(128) NOT NULL,
    `source_id` VARCHAR(512) NOT NULL,
    `local_id` BIGINT,
    `original` LONGTEXT NOT NULL,
    PRIMARY KEY (`kind`, `source_id`),
    KEY `mapped` (`kind`, `local_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin ROW_FORMAT=DYNAMIC;

-- cx-statement
CREATE TABLE `imports` (
    `source` VARCHAR(512) NOT NULL,
    `version` BIGINT NOT NULL,
    `digest` LONGTEXT NOT NULL,
    `completed` BIGINT NOT NULL,
    PRIMARY KEY (`source`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin ROW_FORMAT=DYNAMIC;

-- cx-statement
CREATE TABLE `audit` (
    `id` BIGINT AUTO_INCREMENT NOT NULL,
    `actor` BIGINT,
    `event` LONGTEXT NOT NULL,
    `created` BIGINT NOT NULL,
    PRIMARY KEY (`id`),
    FOREIGN KEY (`actor`) REFERENCES `users` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin ROW_FORMAT=DYNAMIC;

-- cx-statement
CREATE TABLE `site_pages` (
    `id` BIGINT AUTO_INCREMENT NOT NULL,
    `title` LONGTEXT NOT NULL,
    `slug` VARCHAR(255) COLLATE utf8mb4_unicode_ci NOT NULL,
    `body` LONGTEXT NOT NULL,
    `state` LONGTEXT NOT NULL DEFAULT ('draft'),
    `access` LONGTEXT NOT NULL DEFAULT ('admin'),
    `team` BIGINT,
    `updated` BIGINT NOT NULL,
    `revision` BIGINT NOT NULL DEFAULT 1,
    PRIMARY KEY (`id`),
    UNIQUE KEY `unique_slug` (`slug`),
    CHECK (`state` IN ('draft','published','archived')),
    FOREIGN KEY (`team`) REFERENCES `teams` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin ROW_FORMAT=DYNAMIC;

-- cx-statement
CREATE TABLE `page_versions` (
    `page` BIGINT NOT NULL,
    `revision` BIGINT NOT NULL,
    `title` LONGTEXT NOT NULL,
    `slug` LONGTEXT NOT NULL,
    `body` LONGTEXT NOT NULL,
    `author` BIGINT,
    `updated` BIGINT NOT NULL,
    PRIMARY KEY (`page`, `revision`),
    FOREIGN KEY (`page`) REFERENCES `site_pages` (`id`),
    FOREIGN KEY (`author`) REFERENCES `users` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin ROW_FORMAT=DYNAMIC;

-- cx-statement
CREATE TABLE `menu_items` (
    `id` BIGINT AUTO_INCREMENT NOT NULL,
    `parent` BIGINT,
    `label` LONGTEXT NOT NULL,
    `kind` LONGTEXT NOT NULL,
    `target` LONGTEXT NOT NULL DEFAULT (''),
    `position` BIGINT NOT NULL DEFAULT 0,
    `enabled` BIGINT NOT NULL DEFAULT 0,
    `separate` BIGINT NOT NULL DEFAULT 0,
    `access` LONGTEXT NOT NULL DEFAULT ('admin'),
    `team` BIGINT,
    `revision` BIGINT NOT NULL DEFAULT 1,
    PRIMARY KEY (`id`),
    KEY `navigation_order` (`parent`, `position`, `id`),
    FOREIGN KEY (`parent`) REFERENCES `menu_items` (`id`),
    FOREIGN KEY (`team`) REFERENCES `teams` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin ROW_FORMAT=DYNAMIC;

-- cx-statement
CREATE TABLE `registration_requests` (
    `id` BIGINT AUTO_INCREMENT NOT NULL,
    `name` LONGTEXT NOT NULL,
    `email` LONGTEXT NOT NULL,
    `password` VARCHAR(255) NOT NULL,
    `method` LONGTEXT NOT NULL,
    `digest` LONGTEXT,
    `created` BIGINT NOT NULL,
    `expires` BIGINT NOT NULL,
    `attempts` BIGINT NOT NULL DEFAULT 0,
    PRIMARY KEY (`id`),
    KEY `signup_expiry` (`expires`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin ROW_FORMAT=DYNAMIC;

-- cx-statement
CREATE TABLE `guard_events` (
    `id` BIGINT AUTO_INCREMENT NOT NULL,
    `created` BIGINT NOT NULL,
    `reason` LONGTEXT NOT NULL,
    `area` LONGTEXT NOT NULL,
    PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin ROW_FORMAT=DYNAMIC;

-- cx-statement
CREATE TABLE `two_step` (
    `user` BIGINT NOT NULL,
    `secret` LONGTEXT NOT NULL,
    `last_step` BIGINT NOT NULL DEFAULT -1,
    PRIMARY KEY (`user`),
    FOREIGN KEY (`user`) REFERENCES `users` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin ROW_FORMAT=DYNAMIC;

-- cx-statement
CREATE TABLE `recovery_codes` (
    `user` BIGINT NOT NULL,
    `digest` VARCHAR(255) NOT NULL,
    PRIMARY KEY (`user`, `digest`),
    FOREIGN KEY (`user`) REFERENCES `users` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin ROW_FORMAT=DYNAMIC;

-- cx-statement
CREATE TABLE `events` (
    `id` BIGINT AUTO_INCREMENT NOT NULL,
    `source_id` BIGINT,
    `author` BIGINT,
    `title` LONGTEXT NOT NULL,
    `body` LONGTEXT NOT NULL DEFAULT (''),
    `url` LONGTEXT NOT NULL DEFAULT (''),
    `starts` BIGINT NOT NULL,
    `ends` BIGINT NOT NULL,
    `timezone` LONGTEXT NOT NULL,
    `all_day` BIGINT NOT NULL DEFAULT 0,
    `recurrence` VARCHAR(32) NOT NULL DEFAULT 'none',
    `repeat_every` BIGINT NOT NULL DEFAULT 1,
    `until_date` LONGTEXT,
    `access` LONGTEXT NOT NULL DEFAULT ('admin'),
    `team` BIGINT,
    `hidden` BIGINT NOT NULL DEFAULT 1,
    `review` LONGTEXT NOT NULL DEFAULT (''),
    `cover_path` LONGTEXT NOT NULL DEFAULT (''),
    `updated` BIGINT NOT NULL,
    `revision` BIGINT NOT NULL DEFAULT 1,
    `venue` LONGTEXT NOT NULL DEFAULT (''),
    `place_id` LONGTEXT NOT NULL DEFAULT (''),
    PRIMARY KEY (`id`),
    UNIQUE KEY `unique_source_id` (`source_id`),
    KEY `event_schedule` (`hidden`, `recurrence`, `ends`, `starts`),
    CHECK (`all_day` IN (0,1)),
    CHECK (`recurrence` IN ('none','daily','weekly','monthly','yearly')),
    CHECK (`repeat_every` BETWEEN 1 AND 99),
    CHECK (`access` IN ('admin','members','groups','public')),
    CHECK (`hidden` IN (0,1)),
    CHECK (`ends`>=`starts`),
    CHECK (`access`<>'groups' OR `team` IS NOT NULL),
    FOREIGN KEY (`author`) REFERENCES `users` (`id`),
    FOREIGN KEY (`team`) REFERENCES `teams` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin ROW_FORMAT=DYNAMIC;

-- cx-statement
CREATE TABLE `activation_requests` (
    `ticket` VARCHAR(255) NOT NULL,
    `user` BIGINT,
    `version` BIGINT,
    `address_hash` LONGTEXT NOT NULL,
    `expires` BIGINT NOT NULL,
    `queued` BIGINT NOT NULL DEFAULT 1,
    `digest` LONGTEXT,
    `attempts` BIGINT NOT NULL DEFAULT 0,
    PRIMARY KEY (`ticket`),
    KEY `pending_activations` (`queued`, `expires`),
    KEY `activation_expiry` (`expires`),
    CHECK (`queued` IN (0,1)),
    FOREIGN KEY (`user`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin ROW_FORMAT=DYNAMIC;

-- cx-statement
CREATE TABLE `themes` (
    `id` BIGINT AUTO_INCREMENT NOT NULL,
    `name` VARCHAR(255) COLLATE utf8mb4_unicode_ci NOT NULL,
    `enabled` BIGINT NOT NULL DEFAULT 0,
    `revision` BIGINT NOT NULL DEFAULT 1,
    `palette` LONGTEXT NOT NULL DEFAULT ('{}'),
    PRIMARY KEY (`id`),
    UNIQUE KEY `unique_name` (`name`),
    CHECK (`enabled` IN (0,1))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin ROW_FORMAT=DYNAMIC;

-- cx-statement
CREATE TABLE `theme_fields` (
    `theme` BIGINT NOT NULL,
    `name` VARCHAR(512) NOT NULL,
    `value` LONGTEXT NOT NULL,
    PRIMARY KEY (`theme`, `name`),
    FOREIGN KEY (`theme`) REFERENCES `themes` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin ROW_FORMAT=DYNAMIC;

-- cx-statement
CREATE TABLE `theme_choices` (
    `user` BIGINT NOT NULL,
    `theme` BIGINT NOT NULL,
    PRIMARY KEY (`user`),
    FOREIGN KEY (`user`) REFERENCES `users` (`id`) ON DELETE CASCADE,
    FOREIGN KEY (`theme`) REFERENCES `themes` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin ROW_FORMAT=DYNAMIC;

-- cx-statement
CREATE TABLE `native_files` (
    `file` BIGINT NOT NULL,
    `store` LONGTEXT NOT NULL,
    `token` VARCHAR(64) NOT NULL,
    `sha256` VARCHAR(64) NOT NULL,
    PRIMARY KEY (`file`),
    UNIQUE KEY `unique_token` (`token`),
    CHECK (CHAR_LENGTH(`store`) BETWEEN 1 AND 32),
    CHECK (CHAR_LENGTH(`token`)=64 AND `token` NOT REGEXP '[^a-f0-9]'),
    CHECK (CHAR_LENGTH(`sha256`)=64 AND `sha256` NOT REGEXP '[^a-f0-9]'),
    FOREIGN KEY (`file`) REFERENCES `files` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin ROW_FORMAT=DYNAMIC;

-- cx-statement
CREATE TABLE `media_sizes` (
    `file` BIGINT NOT NULL,
    `actual` BIGINT NOT NULL,
    PRIMARY KEY (`file`),
    CHECK (`actual`>0),
    FOREIGN KEY (`file`) REFERENCES `media` (`file`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin ROW_FORMAT=DYNAMIC;

-- cx-statement
CREATE TABLE `gallery_albums` (
    `id` BIGINT AUTO_INCREMENT NOT NULL,
    `title` LONGTEXT NOT NULL,
    `description` LONGTEXT NOT NULL DEFAULT (''),
    `access` LONGTEXT NOT NULL DEFAULT ('admin'),
    `archived` BIGINT NOT NULL DEFAULT 0,
    `allow_members` BIGINT NOT NULL DEFAULT 0,
    `created` BIGINT NOT NULL,
    `updated` BIGINT NOT NULL,
    `revision` BIGINT NOT NULL DEFAULT 1,
    PRIMARY KEY (`id`),
    KEY `gallery_album_order` (`archived`, `updated` DESC, `id` DESC),
    CHECK (CHAR_LENGTH(`title`) BETWEEN 1 AND 120),
    CHECK (CHAR_LENGTH(`description`)<=2000),
    CHECK (`access` IN ('public','members','admin')),
    CHECK (`archived` IN (0,1)),
    CHECK (`allow_members` IN (0,1))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin ROW_FORMAT=DYNAMIC;

-- cx-statement
CREATE TABLE `gallery_images` (
    `id` BIGINT AUTO_INCREMENT NOT NULL,
    `album` BIGINT NOT NULL,
    `author` BIGINT,
    `caption` LONGTEXT NOT NULL DEFAULT (''),
    `state` VARCHAR(64) NOT NULL DEFAULT 'pending',
    `created` BIGINT NOT NULL,
    `updated` BIGINT NOT NULL,
    `revision` BIGINT NOT NULL DEFAULT 1,
    `width` BIGINT NOT NULL,
    `height` BIGINT NOT NULL,
    `mime` LONGTEXT NOT NULL,
    `bytes` BIGINT NOT NULL,
    `photo` LONGBLOB NOT NULL,
    `thumb` LONGBLOB NOT NULL,
    PRIMARY KEY (`id`),
    KEY `gallery_album_images` (`album`, `state`, `created` DESC, `id` DESC),
    KEY `gallery_recent_images` (`state`, `created` DESC, `id` DESC),
    KEY `gallery_author_images` (`author`, `created` DESC, `id` DESC),
    CHECK (CHAR_LENGTH(`caption`)<=1000),
    CHECK (`state` IN ('published','pending','hidden','rejected')),
    CHECK (`width` BETWEEN 1 AND 1920),
    CHECK (`height` BETWEEN 1 AND 1920),
    CHECK (`mime` IN ('image/jpeg','image/png')),
    CHECK (`bytes`>0),
    CHECK (`photo` IS NOT NULL AND OCTET_LENGTH(`photo`)=`bytes`),
    CHECK (`thumb` IS NOT NULL AND OCTET_LENGTH(`thumb`)>0),
    FOREIGN KEY (`album`) REFERENCES `gallery_albums` (`id`),
    FOREIGN KEY (`author`) REFERENCES `users` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin ROW_FORMAT=DYNAMIC;

-- cx-statement
CREATE TABLE `storage_budget` (
    `id` BIGINT NOT NULL,
    `daily_mib` BIGINT NOT NULL DEFAULT 50,
    `total_mib` BIGINT NOT NULL DEFAULT 10240,
    `database_bytes` BIGINT NOT NULL,
    `folder_bytes` BIGINT NOT NULL,
    `gallery_bytes` BIGINT NOT NULL,
    PRIMARY KEY (`id`),
    CHECK (`id`=1),
    CHECK (`daily_mib`>=0),
    CHECK (`total_mib`>=0),
    CHECK (`database_bytes`>=0),
    CHECK (`folder_bytes`>=0),
    CHECK (`gallery_bytes`>=0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin ROW_FORMAT=DYNAMIC;

-- cx-statement
CREATE TABLE `member_upload_usage` (
    `member` BIGINT NOT NULL,
    `day` BIGINT NOT NULL,
    `bytes` BIGINT NOT NULL,
    PRIMARY KEY (`member`),
    CHECK (`bytes`>0),
    FOREIGN KEY (`member`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin ROW_FORMAT=DYNAMIC;

-- cx-statement
CREATE TABLE `clubs` (
    `id` BIGINT AUTO_INCREMENT NOT NULL,
    `name` VARCHAR(512) NOT NULL,
    `description` LONGTEXT NOT NULL DEFAULT (''),
    `mode` VARCHAR(64) NOT NULL DEFAULT 'private',
    `archived` BIGINT NOT NULL DEFAULT 1,
    `created` BIGINT NOT NULL,
    `updated` BIGINT NOT NULL,
    `revision` BIGINT NOT NULL DEFAULT 1,
    `source_id` BIGINT,
    `source_type` LONGTEXT,
    `source_owner` BIGINT,
    PRIMARY KEY (`id`),
    UNIQUE KEY `unique_source_id` (`source_id`),
    KEY `clubs_listing` (`archived`, `mode`, `name`, `id`),
    CHECK (`mode` IN ('private','approval','open')),
    CHECK (`archived` IN (0,1)),
    FOREIGN KEY (`source_owner`) REFERENCES `users` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin ROW_FORMAT=DYNAMIC;

-- cx-statement
CREATE TABLE `club_members` (
    `club` BIGINT NOT NULL,
    `user` BIGINT NOT NULL,
    `state` VARCHAR(64) NOT NULL,
    `joined` BIGINT NOT NULL,
    `revision` BIGINT NOT NULL DEFAULT 1,
    `source_role` LONGTEXT,
    PRIMARY KEY (`club`, `user`),
    KEY `club_members_review` (`club`, `state`, `joined`, `user`),
    KEY `club_members_by_user` (`user`, `state`, `club`),
    CHECK (`state` IN ('pending','active','left','blocked','review','inactive')),
    FOREIGN KEY (`club`) REFERENCES `clubs` (`id`),
    FOREIGN KEY (`user`) REFERENCES `users` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin ROW_FORMAT=DYNAMIC;

-- cx-statement
CREATE TABLE `club_forums` (
    `club` BIGINT NOT NULL,
    `board` BIGINT NOT NULL,
    PRIMARY KEY (`club`, `board`),
    UNIQUE KEY `unique_board` (`board`),
    FOREIGN KEY (`club`) REFERENCES `clubs` (`id`),
    FOREIGN KEY (`board`) REFERENCES `boards` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin ROW_FORMAT=DYNAMIC;

-- cx-statement
CREATE TABLE `club_topics` (
    `id` BIGINT AUTO_INCREMENT NOT NULL,
    `club` BIGINT NOT NULL,
    `author` BIGINT NOT NULL,
    `title` LONGTEXT NOT NULL,
    `created` BIGINT NOT NULL,
    `updated` BIGINT NOT NULL,
    `revision` BIGINT NOT NULL DEFAULT 1,
    `locked` BIGINT NOT NULL DEFAULT 0,
    `hidden` BIGINT NOT NULL DEFAULT 0,
    PRIMARY KEY (`id`),
    KEY `club_activity` (`club`, `hidden`, `updated` DESC, `id` DESC),
    CHECK (`locked` IN (0,1)),
    CHECK (`hidden` IN (0,1)),
    FOREIGN KEY (`club`) REFERENCES `clubs` (`id`),
    FOREIGN KEY (`author`) REFERENCES `users` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin ROW_FORMAT=DYNAMIC;

-- cx-statement
CREATE TABLE `club_posts` (
    `id` BIGINT AUTO_INCREMENT NOT NULL,
    `topic` BIGINT NOT NULL,
    `author` BIGINT NOT NULL,
    `body` LONGTEXT NOT NULL,
    `created` BIGINT NOT NULL,
    `revision` BIGINT NOT NULL DEFAULT 1,
    `hidden` BIGINT NOT NULL DEFAULT 0,
    PRIMARY KEY (`id`),
    KEY `club_thread` (`topic`, `hidden`, `created`, `id`),
    KEY `club_author` (`author`, `created` DESC),
    CHECK (`hidden` IN (0,1)),
    FOREIGN KEY (`topic`) REFERENCES `club_topics` (`id`),
    FOREIGN KEY (`author`) REFERENCES `users` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin ROW_FORMAT=DYNAMIC;

-- cx-statement
CREATE TABLE `blog_categories` (
    `id` BIGINT AUTO_INCREMENT NOT NULL,
    `name` LONGTEXT NOT NULL,
    `description` LONGTEXT NOT NULL DEFAULT (''),
    `access` LONGTEXT NOT NULL DEFAULT ('admin'),
    `locked` BIGINT NOT NULL DEFAULT 0,
    `revision` BIGINT NOT NULL DEFAULT 1,
    `source_id` BIGINT,
    PRIMARY KEY (`id`),
    UNIQUE KEY `unique_source_id` (`source_id`),
    CHECK (CHAR_LENGTH(`name`) BETWEEN 1 AND 120),
    CHECK (CHAR_LENGTH(`description`)<=2000),
    CHECK (`access` IN ('public','members','staff','admin')),
    CHECK (`locked` IN (0,1))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin ROW_FORMAT=DYNAMIC;

-- cx-statement
CREATE TABLE `blog_entries` (
    `id` BIGINT AUTO_INCREMENT NOT NULL,
    `category` BIGINT NOT NULL,
    `author` BIGINT,
    `title` LONGTEXT NOT NULL,
    `body` LONGTEXT NOT NULL,
    `state` VARCHAR(64) NOT NULL,
    `comments_open` BIGINT NOT NULL DEFAULT 1,
    `created` BIGINT NOT NULL,
    `updated` BIGINT NOT NULL,
    `published` BIGINT,
    `revision` BIGINT NOT NULL DEFAULT 1,
    `source_id` BIGINT,
    PRIMARY KEY (`id`),
    UNIQUE KEY `unique_source_id` (`source_id`),
    KEY `blog_timeline` (`state`, `published` DESC, `id` DESC),
    KEY `blog_category_entries` (`category`, `state`, `published` DESC, `id` DESC),
    KEY `blog_by_author` (`author`, `updated` DESC, `id` DESC),
    KEY `blog_review_entries` (`state`, `updated`, `id`),
    CHECK (CHAR_LENGTH(`title`) BETWEEN 1 AND 180),
    CHECK (CHAR_LENGTH(`body`)>0),
    CHECK (`state` IN ('draft','pending','published','hidden','rejected','staged')),
    CHECK (`comments_open` IN (0,1)),
    FOREIGN KEY (`category`) REFERENCES `blog_categories` (`id`),
    FOREIGN KEY (`author`) REFERENCES `users` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin ROW_FORMAT=DYNAMIC;

-- cx-statement
CREATE TABLE `blog_comments` (
    `id` BIGINT AUTO_INCREMENT NOT NULL,
    `entry` BIGINT NOT NULL,
    `author` BIGINT,
    `body` LONGTEXT NOT NULL,
    `state` VARCHAR(64) NOT NULL,
    `created` BIGINT NOT NULL,
    `updated` BIGINT NOT NULL,
    `revision` BIGINT NOT NULL DEFAULT 1,
    `source_id` BIGINT,
    PRIMARY KEY (`id`),
    UNIQUE KEY `unique_source_id` (`source_id`),
    KEY `blog_comment_order` (`entry`, `created`, `id`),
    KEY `blog_visible_comments` (`entry`, `state`, `created`, `id`),
    KEY `blog_comments_by_author` (`author`, `updated` DESC, `id` DESC),
    KEY `blog_review_comments` (`state`, `updated`, `id`),
    CHECK (CHAR_LENGTH(`body`)>0),
    CHECK (`state` IN ('pending','published','hidden','rejected','staged')),
    FOREIGN KEY (`entry`) REFERENCES `blog_entries` (`id`),
    FOREIGN KEY (`author`) REFERENCES `users` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin ROW_FORMAT=DYNAMIC;

-- cx-statement
CREATE TABLE `courses` (
    `id` BIGINT AUTO_INCREMENT NOT NULL,
    `title` LONGTEXT NOT NULL,
    `summary` LONGTEXT NOT NULL DEFAULT (''),
    `author` BIGINT NOT NULL,
    `access` LONGTEXT NOT NULL DEFAULT ('members'),
    `team` BIGINT,
    `status` VARCHAR(64) NOT NULL DEFAULT 'draft',
    `created` BIGINT NOT NULL,
    `updated` BIGINT NOT NULL,
    `revision` BIGINT NOT NULL DEFAULT 1,
    PRIMARY KEY (`id`),
    KEY `course_catalog` (`status`, `updated` DESC, `id` DESC),
    CHECK (CHAR_LENGTH(`title`) BETWEEN 1 AND 150),
    CHECK (CHAR_LENGTH(`summary`)<=2000),
    CHECK (`access` IN ('public','members','groups','admin')),
    CHECK (`status` IN ('draft','published','archived')),
    CHECK ((`access`='groups')=(`team` IS NOT NULL)),
    FOREIGN KEY (`author`) REFERENCES `users` (`id`),
    FOREIGN KEY (`team`) REFERENCES `teams` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin ROW_FORMAT=DYNAMIC;

-- cx-statement
CREATE TABLE `course_modules` (
    `id` BIGINT AUTO_INCREMENT NOT NULL,
    `course` BIGINT NOT NULL,
    `title` LONGTEXT NOT NULL,
    `position` BIGINT NOT NULL DEFAULT 10,
    `enabled` BIGINT NOT NULL DEFAULT 1,
    PRIMARY KEY (`id`),
    KEY `course_module_order` (`course`, `position`, `id`),
    CHECK (CHAR_LENGTH(`title`) BETWEEN 1 AND 150),
    CHECK (`enabled` IN (0,1)),
    FOREIGN KEY (`course`) REFERENCES `courses` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin ROW_FORMAT=DYNAMIC;

-- cx-statement
CREATE TABLE `course_lessons` (
    `id` BIGINT AUTO_INCREMENT NOT NULL,
    `module` BIGINT NOT NULL,
    `title` LONGTEXT NOT NULL,
    `body` LONGTEXT NOT NULL,
    `pass_mark` BIGINT NOT NULL DEFAULT 80,
    `position` BIGINT NOT NULL DEFAULT 10,
    `enabled` BIGINT NOT NULL DEFAULT 1,
    `version` BIGINT NOT NULL DEFAULT 1,
    PRIMARY KEY (`id`),
    KEY `course_lesson_order` (`module`, `position`, `id`),
    CHECK (CHAR_LENGTH(`title`) BETWEEN 1 AND 150),
    CHECK (CHAR_LENGTH(`body`) BETWEEN 1 AND 50000),
    CHECK (`pass_mark` BETWEEN 1 AND 100),
    CHECK (`enabled` IN (0,1)),
    FOREIGN KEY (`module`) REFERENCES `course_modules` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin ROW_FORMAT=DYNAMIC;

-- cx-statement
CREATE TABLE `course_questions` (
    `id` BIGINT AUTO_INCREMENT NOT NULL,
    `lesson` BIGINT NOT NULL,
    `prompt` LONGTEXT NOT NULL,
    `choices` LONGTEXT NOT NULL,
    `correct` BIGINT NOT NULL,
    `position` BIGINT NOT NULL DEFAULT 10,
    `enabled` BIGINT NOT NULL DEFAULT 1,
    PRIMARY KEY (`id`),
    KEY `course_question_order` (`lesson`, `position`, `id`),
    CHECK (CHAR_LENGTH(`prompt`) BETWEEN 1 AND 500),
    CHECK (`correct` BETWEEN 1 AND 4),
    CHECK (`enabled` IN (0,1)),
    FOREIGN KEY (`lesson`) REFERENCES `course_lessons` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin ROW_FORMAT=DYNAMIC;

-- cx-statement
CREATE TABLE `course_enrollments` (
    `course` BIGINT NOT NULL,
    `learner` BIGINT NOT NULL,
    `joined` BIGINT NOT NULL,
    PRIMARY KEY (`course`, `learner`),
    KEY `course_student` (`learner`, `course`),
    FOREIGN KEY (`course`) REFERENCES `courses` (`id`),
    FOREIGN KEY (`learner`) REFERENCES `users` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin ROW_FORMAT=DYNAMIC;

-- cx-statement
CREATE TABLE `course_progress` (
    `learner` BIGINT NOT NULL,
    `lesson` BIGINT NOT NULL,
    `version` BIGINT NOT NULL,
    `attempts` BIGINT NOT NULL,
    `score` BIGINT NOT NULL,
    `completed` BIGINT,
    `updated` BIGINT NOT NULL,
    PRIMARY KEY (`learner`, `lesson`, `version`),
    CHECK (`attempts`>0),
    CHECK (`score` BETWEEN 0 AND 100),
    FOREIGN KEY (`learner`) REFERENCES `users` (`id`),
    FOREIGN KEY (`lesson`) REFERENCES `course_lessons` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin ROW_FORMAT=DYNAMIC;

-- cx-statement
CREATE TABLE `feedback` (
    `id` BIGINT AUTO_INCREMENT NOT NULL,
    `download` BIGINT,
    `event` BIGINT,
    `kind` LONGTEXT NOT NULL,
    `author` BIGINT,
    `anonymous` BIGINT NOT NULL DEFAULT 0,
    `created` BIGINT NOT NULL,
    `body` LONGTEXT NOT NULL,
    `rating` BIGINT,
    `response` LONGTEXT NOT NULL DEFAULT (''),
    `version` LONGTEXT NOT NULL DEFAULT (''),
    `state` VARCHAR(64) NOT NULL DEFAULT 'pending',
    `revision` BIGINT NOT NULL DEFAULT 1,
    `source_dataset` VARCHAR(255),
    `source_id` BIGINT,
    `source_state` BIGINT,
    `source_note` LONGTEXT NOT NULL DEFAULT (''),
    -- NULL leaves inactive rows outside this uniqueness constraint.
    `cx_active` TINYINT GENERATED ALWAYS AS (CASE WHEN `kind`='review' AND `source_id` IS NULL AND `state`<>'rejected' THEN 1 ELSE NULL END) VIRTUAL INVISIBLE,
    PRIMARY KEY (`id`),
    UNIQUE KEY `unique_source_dataset_source_id` (`source_dataset`, `source_id`),
    KEY `feedback_download` (`download`, `state`, `created` DESC, `id` DESC),
    KEY `feedback_event` (`event`, `state`, `created` DESC, `id` DESC),
    KEY `feedback_moderation` (`state`, `created` DESC, `id` DESC),
    KEY `feedback_author` (`author`, `created` DESC),
    UNIQUE KEY `feedback_one_native_review` (`download`, `author`, `cx_active`),
    CHECK (`kind` IN ('comment','review')),
    CHECK (`anonymous` IN (0,1)),
    CHECK (`rating` BETWEEN 1 AND 5),
    CHECK (`state` IN ('pending','published','hidden','rejected')),
    CHECK ((`download` IS NOT NULL)+(`event` IS NOT NULL)=1),
    CHECK (`kind`='review' OR (`rating` IS NULL AND `response`='' AND `version`='')),
    CHECK (`kind`='comment' OR `download` IS NOT NULL),
    CHECK ((`source_dataset` IS NULL)=(`source_id` IS NULL)),
    FOREIGN KEY (`download`) REFERENCES `downloads` (`id`),
    FOREIGN KEY (`event`) REFERENCES `events` (`id`),
    FOREIGN KEY (`author`) REFERENCES `users` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin ROW_FORMAT=DYNAMIC;

-- cx-statement
CREATE TABLE `shop_products` (
    `id` BIGINT AUTO_INCREMENT NOT NULL,
    `name` VARCHAR(160) NOT NULL,
    `description` LONGTEXT NOT NULL DEFAULT (''),
    `category` VARCHAR(120) NOT NULL DEFAULT '',
    `access` VARCHAR(32) NOT NULL DEFAULT 'hidden',
    `currency` LONGTEXT NOT NULL,
    `price` BIGINT,
    `stock` BIGINT,
    `days` BIGINT NOT NULL DEFAULT 0,
    `created` BIGINT NOT NULL,
    `updated` BIGINT NOT NULL,
    `revision` BIGINT NOT NULL DEFAULT 1,
    `source_id` BIGINT,
    `source_prices` LONGTEXT,
    `source_plan` BIGINT NOT NULL DEFAULT 0,
    PRIMARY KEY (`id`),
    UNIQUE KEY `unique_source_id` (`source_id`),
    KEY `shop_catalog` (`access`, `category`, `name`, `id`),
    CHECK (CHAR_LENGTH(`name`) BETWEEN 1 AND 160),
    CHECK (CHAR_LENGTH(`category`)<=120),
    CHECK (`access` IN ('hidden','members','public')),
    CHECK (`currency` IN ('USD','GBP','EUR')),
    CHECK (`price` BETWEEN 0 AND 9999999999),
    CHECK (`stock` IS NULL OR `stock`>=0),
    CHECK (`days` BETWEEN 0 AND 3650),
    CHECK (`access`='hidden' OR `price` IS NOT NULL)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin ROW_FORMAT=DYNAMIC;

-- cx-statement
CREATE TABLE `shop_cart` (
    `member` BIGINT NOT NULL,
    `product` BIGINT NOT NULL,
    `quantity` BIGINT NOT NULL,
    `revision` BIGINT NOT NULL,
    `token` LONGTEXT NOT NULL,
    PRIMARY KEY (`member`, `product`),
    CHECK (`quantity` BETWEEN 1 AND 99),
    FOREIGN KEY (`member`) REFERENCES `users` (`id`) ON DELETE CASCADE,
    FOREIGN KEY (`product`) REFERENCES `shop_products` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin ROW_FORMAT=DYNAMIC;

-- cx-statement
CREATE TABLE `shop_orders` (
    `id` BIGINT AUTO_INCREMENT NOT NULL,
    `member` BIGINT NOT NULL,
    `state` VARCHAR(64) NOT NULL,
    `currency` LONGTEXT NOT NULL,
    `total` BIGINT NOT NULL,
    `created` BIGINT NOT NULL,
    `updated` BIGINT NOT NULL,
    PRIMARY KEY (`id`),
    KEY `shop_member_orders` (`member`, `id` DESC),
    KEY `shop_order_queue` (`state`, `id` DESC),
    CHECK (`state` IN ('submitted','confirmed','completed','cancelled','declined')),
    CHECK (`currency` IN ('USD','GBP','EUR')),
    CHECK (`total`>=0),
    FOREIGN KEY (`member`) REFERENCES `users` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin ROW_FORMAT=DYNAMIC;

-- cx-statement
CREATE TABLE `shop_items` (
    `id` BIGINT AUTO_INCREMENT NOT NULL,
    `order_id` BIGINT NOT NULL,
    `product` BIGINT NOT NULL,
    `name` LONGTEXT NOT NULL,
    `price` BIGINT NOT NULL,
    `quantity` BIGINT NOT NULL,
    `days` BIGINT NOT NULL,
    PRIMARY KEY (`id`),
    UNIQUE KEY `unique_order_id_product` (`order_id`, `product`),
    KEY `shop_order_product` (`product`, `order_id`),
    CHECK (`price`>=0),
    CHECK (`quantity` BETWEEN 1 AND 99),
    CHECK (`days` BETWEEN 0 AND 3650),
    FOREIGN KEY (`order_id`) REFERENCES `shop_orders` (`id`),
    FOREIGN KEY (`product`) REFERENCES `shop_products` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin ROW_FORMAT=DYNAMIC;

-- cx-statement
CREATE TABLE `shop_memberships` (
    `item` BIGINT NOT NULL,
    `member` BIGINT NOT NULL,
    `product` BIGINT NOT NULL,
    `starts` BIGINT NOT NULL,
    `expires` BIGINT NOT NULL,
    `ended` BIGINT,
    PRIMARY KEY (`item`),
    KEY `shop_member_terms` (`member`, `product`, `expires` DESC),
    KEY `shop_expiry` (`expires` DESC),
    CHECK (`expires`>`starts`),
    FOREIGN KEY (`item`) REFERENCES `shop_items` (`id`),
    FOREIGN KEY (`member`) REFERENCES `users` (`id`),
    FOREIGN KEY (`product`) REFERENCES `shop_products` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin ROW_FORMAT=DYNAMIC;

-- cx-statement
CREATE TABLE `achievement_ranks` (
    `id` BIGINT AUTO_INCREMENT NOT NULL,
    `title` LONGTEXT NOT NULL,
    `points` BIGINT NOT NULL,
    `enabled` BIGINT NOT NULL DEFAULT 0,
    `source_id` BIGINT,
    `revision` BIGINT NOT NULL DEFAULT 1,
    -- NULL leaves inactive rows outside this uniqueness constraint.
    `cx_active` TINYINT GENERATED ALWAYS AS (CASE WHEN `enabled`=1 THEN 1 ELSE NULL END) VIRTUAL INVISIBLE,
    PRIMARY KEY (`id`),
    UNIQUE KEY `unique_source_id` (`source_id`),
    UNIQUE KEY `achievement_rank_score` (`points`, `cx_active`),
    CHECK (CHAR_LENGTH(`title`) BETWEEN 1 AND 100),
    CHECK (`points`>=0),
    CHECK (`enabled` IN (0,1))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin ROW_FORMAT=DYNAMIC;

-- cx-statement
CREATE TABLE `achievement_badges` (
    `id` BIGINT AUTO_INCREMENT NOT NULL,
    `title` LONGTEXT NOT NULL,
    `description` LONGTEXT NOT NULL DEFAULT (''),
    `metric` LONGTEXT NOT NULL DEFAULT ('manual'),
    `target` BIGINT NOT NULL DEFAULT 1,
    `enabled` BIGINT NOT NULL DEFAULT 0,
    `source_id` BIGINT,
    `revision` BIGINT NOT NULL DEFAULT 1,
    PRIMARY KEY (`id`),
    UNIQUE KEY `unique_source_id` (`source_id`),
    CHECK (CHAR_LENGTH(`title`) BETWEEN 1 AND 100),
    CHECK (CHAR_LENGTH(`description`)<=500),
    CHECK (`metric` IN ('manual','posts','answers','likes','points')),
    CHECK (`target`>=1),
    CHECK (`enabled` IN (0,1))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin ROW_FORMAT=DYNAMIC;

-- cx-statement
CREATE TABLE `achievement_awards` (
    `badge` BIGINT NOT NULL,
    `recipient` BIGINT NOT NULL,
    `issued` BIGINT NOT NULL,
    `actor` BIGINT NOT NULL,
    PRIMARY KEY (`badge`, `recipient`),
    KEY `achievement_recipient` (`recipient`, `badge`),
    FOREIGN KEY (`badge`) REFERENCES `achievement_badges` (`id`),
    FOREIGN KEY (`recipient`) REFERENCES `users` (`id`),
    FOREIGN KEY (`actor`) REFERENCES `users` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin ROW_FORMAT=DYNAMIC;

-- cx-statement
CREATE TABLE `achievement_legacy_points` (
    `recipient` BIGINT NOT NULL,
    `points` BIGINT NOT NULL,
    `source_id` BIGINT NOT NULL,
    PRIMARY KEY (`recipient`),
    UNIQUE KEY `unique_source_id` (`source_id`),
    FOREIGN KEY (`recipient`) REFERENCES `users` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin ROW_FORMAT=DYNAMIC;

-- cx-statement
CREATE TABLE `achievement_legacy_awards` (
    `source_id` BIGINT NOT NULL,
    `recipient` BIGINT NOT NULL,
    `badge` BIGINT NOT NULL,
    `issued` BIGINT NOT NULL,
    PRIMARY KEY (`source_id`),
    KEY `achievement_legacy_recipient` (`recipient`, `badge`),
    FOREIGN KEY (`recipient`) REFERENCES `users` (`id`),
    FOREIGN KEY (`badge`) REFERENCES `achievement_badges` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin ROW_FORMAT=DYNAMIC;

-- cx-statement
CREATE TABLE `topic_polls` (
    `topic` BIGINT NOT NULL,
    `questions` LONGTEXT NOT NULL,
    `imported` BIGINT NOT NULL DEFAULT 0,
    `state` VARCHAR(64) NOT NULL,
    `revision` BIGINT NOT NULL DEFAULT 1,
    PRIMARY KEY (`topic`),
    KEY `poll_review` (`state`, `topic`),
    CHECK (`imported` IN(0,1)),
    CHECK (`state` IN('pending','open','closed','hidden')),
    CHECK (`imported`=0 OR `state`<>'open'),
    FOREIGN KEY (`topic`) REFERENCES `topics` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin ROW_FORMAT=DYNAMIC;

-- cx-statement
CREATE TABLE `poll_ballots` (
    `topic` BIGINT NOT NULL,
    `user` BIGINT NOT NULL,
    PRIMARY KEY (`topic`, `user`),
    FOREIGN KEY (`topic`) REFERENCES `topic_polls` (`topic`) ON DELETE CASCADE,
    FOREIGN KEY (`user`) REFERENCES `users` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin ROW_FORMAT=DYNAMIC;

-- cx-statement
CREATE TABLE `poll_counts` (
    `topic` BIGINT NOT NULL,
    `choice` BIGINT NOT NULL,
    `votes` BIGINT NOT NULL DEFAULT 0,
    PRIMARY KEY (`topic`, `choice`),
    FOREIGN KEY (`topic`) REFERENCES `topic_polls` (`topic`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin ROW_FORMAT=DYNAMIC;

-- cx-statement
CREATE TABLE `event_registration` (
    `event` BIGINT NOT NULL,
    `capacity` BIGINT NOT NULL DEFAULT 0,
    `enabled` BIGINT NOT NULL DEFAULT 0,
    PRIMARY KEY (`event`),
    CHECK (`capacity`>=0),
    CHECK (`enabled` IN(0,1)),
    FOREIGN KEY (`event`) REFERENCES `events` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin ROW_FORMAT=DYNAMIC;

-- cx-statement
CREATE TABLE `event_responses` (
    `event` BIGINT NOT NULL,
    `occurrence` BIGINT NOT NULL,
    `member` BIGINT NOT NULL,
    `response` VARCHAR(32) NOT NULL,
    `updated` BIGINT NOT NULL,
    PRIMARY KEY (`event`, `occurrence`, `member`),
    KEY `event_attendance` (`event`, `occurrence`, `response`),
    CHECK (`response` IN('going','interested')),
    FOREIGN KEY (`event`) REFERENCES `event_registration` (`event`) ON DELETE CASCADE,
    FOREIGN KEY (`member`) REFERENCES `users` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin ROW_FORMAT=DYNAMIC;

-- cx-statement
CREATE TABLE `privacy_cases` (
    `id` BIGINT AUTO_INCREMENT NOT NULL,
    `user` BIGINT NOT NULL,
    `kind` VARCHAR(32) NOT NULL,
    `status` VARCHAR(64) NOT NULL DEFAULT 'open',
    `details` LONGTEXT NOT NULL DEFAULT (''),
    `notes` LONGTEXT NOT NULL DEFAULT (''),
    `response` LONGTEXT NOT NULL DEFAULT (''),
    `created` BIGINT NOT NULL,
    `updated` BIGINT NOT NULL,
    `due` VARCHAR(32) NOT NULL DEFAULT '',
    `closed` BIGINT,
    `verified` BIGINT NOT NULL DEFAULT 0,
    `verified_at` BIGINT,
    `verified_by` BIGINT,
    `verified_version` BIGINT,
    `legal_hold` BIGINT NOT NULL DEFAULT 0,
    `revision` BIGINT NOT NULL DEFAULT 1,
    -- NULL leaves inactive rows outside this uniqueness constraint.
    `cx_active` TINYINT GENERATED ALWAYS AS (CASE WHEN `status` IN ('open','review') THEN 1 ELSE NULL END) VIRTUAL INVISIBLE,
    PRIMARY KEY (`id`),
    KEY `privacy_user` (`user`, `created` DESC, `id` DESC),
    KEY `privacy_queue` (`status`, `due`, `created`, `id`),
    KEY `privacy_holds` (`user`, `legal_hold`),
    UNIQUE KEY `privacy_active_request` (`user`, `kind`, `cx_active`),
    CHECK (`kind` IN ('access','export','correction','deletion','restriction','objection','withdrawal','limit')),
    CHECK (`status` IN ('open','review','completed','declined')),
    CHECK (`verified` IN (0,1)),
    CHECK (`legal_hold` IN (0,1)),
    CHECK ((`status` IN ('completed','declined'))=(`closed` IS NOT NULL)),
    CHECK (`verified`=0 OR (`verified_by` IS NOT NULL AND `verified_at` IS NOT NULL AND `verified_version` IS NOT NULL)),
    CHECK (`status`<>'completed' OR `verified`=1),
    FOREIGN KEY (`user`) REFERENCES `users` (`id`),
    FOREIGN KEY (`verified_by`) REFERENCES `users` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin ROW_FORMAT=DYNAMIC;

-- cx-statement
CREATE TABLE `privacy_case_holds` (
    `id` BIGINT AUTO_INCREMENT NOT NULL,
    `request` BIGINT NOT NULL,
    `actor` BIGINT NOT NULL,
    `active` BIGINT NOT NULL,
    `reason` LONGTEXT NOT NULL,
    `created` BIGINT NOT NULL,
    PRIMARY KEY (`id`),
    KEY `privacy_hold_history` (`request`, `id` DESC),
    CHECK (`active` IN (0,1)),
    FOREIGN KEY (`request`) REFERENCES `privacy_cases` (`id`),
    FOREIGN KEY (`actor`) REFERENCES `users` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin ROW_FORMAT=DYNAMIC;

-- cx-statement
CREATE TABLE `status_updates` (
    `id` BIGINT AUTO_INCREMENT NOT NULL,
    `source_id` BIGINT,
    `profile` BIGINT NOT NULL,
    `author` BIGINT NOT NULL,
    `body` LONGTEXT NOT NULL,
    `created` BIGINT NOT NULL,
    `updated` BIGINT NOT NULL,
    `state` VARCHAR(64) NOT NULL DEFAULT 'draft',
    `locked` BIGINT NOT NULL DEFAULT 0,
    `revision` BIGINT NOT NULL DEFAULT 1,
    PRIMARY KEY (`id`),
    UNIQUE KEY `unique_source_id` (`source_id`),
    KEY `status_updates_feed` (`state`, `created` DESC, `id` DESC),
    KEY `status_updates_profile` (`profile`, `state`, `created` DESC, `id` DESC),
    KEY `status_updates_author` (`author`, `created` DESC, `id` DESC),
    CHECK (CHAR_LENGTH(`body`) BETWEEN 1 AND 50000),
    CHECK (`state` IN ('draft','pending','published','hidden','rejected')),
    CHECK (`locked` IN (0,1)),
    FOREIGN KEY (`profile`) REFERENCES `users` (`id`),
    FOREIGN KEY (`author`) REFERENCES `users` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin ROW_FORMAT=DYNAMIC;

-- cx-statement
CREATE TABLE `status_replies` (
    `id` BIGINT AUTO_INCREMENT NOT NULL,
    `source_id` BIGINT,
    `parent` BIGINT NOT NULL,
    `author` BIGINT NOT NULL,
    `body` LONGTEXT NOT NULL,
    `created` BIGINT NOT NULL,
    `updated` BIGINT NOT NULL,
    `state` VARCHAR(64) NOT NULL DEFAULT 'draft',
    `revision` BIGINT NOT NULL DEFAULT 1,
    PRIMARY KEY (`id`),
    UNIQUE KEY `unique_source_id` (`source_id`),
    KEY `status_replies_order` (`parent`, `state`, `created`, `id`),
    KEY `status_replies_review` (`state`, `created` DESC, `id` DESC),
    CHECK (CHAR_LENGTH(`body`) BETWEEN 1 AND 50000),
    CHECK (`state` IN ('draft','pending','published','hidden','rejected')),
    FOREIGN KEY (`parent`) REFERENCES `status_updates` (`id`),
    FOREIGN KEY (`author`) REFERENCES `users` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin ROW_FORMAT=DYNAMIC;

-- cx-statement
CREATE TABLE `security_events` (
    `seq` BIGINT NOT NULL,
    `at` BIGINT NOT NULL,
    `actor` BIGINT NOT NULL,
    `event` LONGTEXT NOT NULL,
    `result` LONGTEXT NOT NULL,
    `reference` BIGINT NOT NULL,
    `digest` LONGTEXT NOT NULL,
    `prior` LONGTEXT NOT NULL,
    `seal` LONGTEXT NOT NULL,
    PRIMARY KEY (`seq`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin ROW_FORMAT=DYNAMIC;

-- cx-statement
CREATE TABLE `post_revisions` (
    `id` BIGINT AUTO_INCREMENT NOT NULL,
    `post` BIGINT NOT NULL,
    `editor` BIGINT NOT NULL,
    `previous` LONGTEXT NOT NULL,
    `changed` BIGINT NOT NULL,
    `reason` LONGTEXT NOT NULL,
    PRIMARY KEY (`id`),
    KEY `changes_by_post` (`post`, `id`),
    FOREIGN KEY (`post`) REFERENCES `posts` (`id`),
    FOREIGN KEY (`editor`) REFERENCES `users` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin ROW_FORMAT=DYNAMIC;

-- cx-statement
CREATE TABLE `moderation_cases` (
    `id` BIGINT AUTO_INCREMENT NOT NULL,
    `origin` VARCHAR(32) NOT NULL,
    `source_id` BIGINT,
    `member` BIGINT,
    `source_member` BIGINT,
    `subject` LONGTEXT NOT NULL,
    `material` LONGTEXT NOT NULL DEFAULT (''),
    `state` VARCHAR(64) NOT NULL DEFAULT 'open',
    `created` BIGINT NOT NULL,
    `updated` BIGINT NOT NULL,
    `revision` BIGINT NOT NULL DEFAULT 1,
    PRIMARY KEY (`id`),
    UNIQUE KEY `unique_origin_source_id` (`origin`, `source_id`),
    UNIQUE KEY `unique_id_origin_member` (`id`, `origin`, `member`),
    KEY `moderation_case_queue` (`state`, `updated` DESC, `id` DESC),
    KEY `moderation_case_member` (`member`, `updated` DESC, `id` DESC),
    CHECK (`origin` IN ('native','warning','report')),
    CHECK (CHAR_LENGTH(`subject`) BETWEEN 1 AND 160),
    CHECK (`state` IN ('open','closed')),
    CHECK ((`origin`='native')=(`source_id` IS NULL)),
    CHECK (`origin`<>'native' OR `member` IS NOT NULL),
    FOREIGN KEY (`member`) REFERENCES `users` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin ROW_FORMAT=DYNAMIC;

-- cx-statement
CREATE TABLE `moderation_reports` (
    `source_id` BIGINT NOT NULL,
    `parent` BIGINT NOT NULL,
    `reporter_source` BIGINT,
    `reported` BIGINT NOT NULL,
    `category` LONGTEXT NOT NULL DEFAULT (''),
    `body` LONGTEXT NOT NULL,
    PRIMARY KEY (`source_id`),
    KEY `moderation_report_case` (`parent`, `reported`, `source_id`),
    FOREIGN KEY (`parent`) REFERENCES `moderation_cases` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin ROW_FORMAT=DYNAMIC;

-- cx-statement
CREATE TABLE `moderation_history` (
    `id` BIGINT AUTO_INCREMENT NOT NULL,
    `parent` BIGINT NOT NULL,
    `actor` BIGINT,
    `event` LONGTEXT NOT NULL,
    `note` LONGTEXT NOT NULL DEFAULT (''),
    `created` BIGINT NOT NULL,
    PRIMARY KEY (`id`),
    KEY `moderation_history_case` (`parent`, `id`),
    CHECK (`event` IN ('opened','note','closed','reopened','issued','withdrawn','acknowledged')),
    FOREIGN KEY (`parent`) REFERENCES `moderation_cases` (`id`),
    FOREIGN KEY (`actor`) REFERENCES `users` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin ROW_FORMAT=DYNAMIC;

-- cx-statement
CREATE TABLE `moderation_notices` (
    `id` BIGINT AUTO_INCREMENT NOT NULL,
    `parent` BIGINT NOT NULL,
    `origin` VARCHAR(32) NOT NULL DEFAULT 'native',
    `recipient` BIGINT NOT NULL,
    `title` LONGTEXT NOT NULL,
    `body` LONGTEXT NOT NULL,
    `issued` BIGINT NOT NULL,
    `acknowledged` BIGINT,
    `withdrawn` BIGINT,
    PRIMARY KEY (`id`),
    UNIQUE KEY `unique_parent` (`parent`),
    KEY `moderation_notice_recipient` (`recipient`, `withdrawn`, `issued` DESC, `id` DESC),
    CHECK (`origin`='native'),
    CHECK (CHAR_LENGTH(`title`) BETWEEN 1 AND 160),
    CHECK (CHAR_LENGTH(`body`) BETWEEN 1 AND 5000),
    FOREIGN KEY (`parent`, `origin`, `recipient`) REFERENCES `moderation_cases` (`id`, `origin`, `member`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin ROW_FORMAT=DYNAMIC;

-- cx-statement
CREATE TABLE `download_daily` (
    `download` BIGINT NOT NULL,
    `day` BIGINT NOT NULL,
    `hits` BIGINT NOT NULL,
    PRIMARY KEY (`download`, `day`),
    KEY `downloads_by_day` (`day`, `download`),
    CHECK (`day` >= 0),
    CHECK (`hits` IS NOT NULL AND `hits` > 0),
    FOREIGN KEY (`download`) REFERENCES `downloads` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin ROW_FORMAT=DYNAMIC;

-- cx-statement
CREATE TABLE `shop_payments` (
    `id` BIGINT AUTO_INCREMENT NOT NULL,
    `order_id` BIGINT NOT NULL,
    `member` BIGINT NOT NULL,
    `mode` LONGTEXT NOT NULL,
    `amount` BIGINT NOT NULL,
    `currency` LONGTEXT NOT NULL,
    `tax_enabled` BIGINT NOT NULL,
    `tax` BIGINT,
    `paid_total` BIGINT,
    `state` LONGTEXT NOT NULL,
    `reference` VARCHAR(255) NOT NULL,
    `checkout` VARCHAR(255),
    `intent` VARCHAR(255),
    `event` VARCHAR(255),
    `created` BIGINT NOT NULL,
    `updated` BIGINT NOT NULL,
    `expires` BIGINT,
    -- NULL leaves inactive rows outside this uniqueness constraint.
    `cx_active` TINYINT GENERATED ALWAYS AS (CASE WHEN `state`<>'expired' THEN 1 ELSE NULL END) VIRTUAL INVISIBLE,
    PRIMARY KEY (`id`),
    UNIQUE KEY `unique_reference` (`reference`),
    UNIQUE KEY `unique_checkout` (`checkout`),
    UNIQUE KEY `unique_intent` (`intent`),
    UNIQUE KEY `unique_event` (`event`),
    UNIQUE KEY `shop_payment_active` (`order_id`, `cx_active`),
    KEY `shop_payment_attempt` (`order_id`, `id` DESC),
    CHECK (`mode` IN ('test','live')),
    CHECK (`amount` BETWEEN 1 AND 99999999),
    CHECK (`currency` IN ('USD','GBP','EUR')),
    CHECK (`tax_enabled` IN (0,1)),
    CHECK (`state` IN ('ready','starting','open','paid','expired')),
    CHECK (`state` NOT IN ('open','paid') OR `checkout` IS NOT NULL),
    CHECK ((`state`='paid' AND `intent` IS NOT NULL AND `event` IS NOT NULL AND `tax` IS NOT NULL AND `tax`>=0 AND (`tax_enabled`=1 OR `tax`=0) AND `paid_total` IS NOT NULL AND `paid_total`=`amount`+`tax` AND `paid_total`<=99999999) OR (`state`<>'paid' AND `tax` IS NULL AND `paid_total` IS NULL)),
    FOREIGN KEY (`order_id`) REFERENCES `shop_orders` (`id`),
    FOREIGN KEY (`member`) REFERENCES `users` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin ROW_FORMAT=DYNAMIC;

-- cx-statement
CREATE TABLE `timed_bans` (
    `user` BIGINT NOT NULL,
    `issued` BIGINT NOT NULL,
    `expires` BIGINT NOT NULL,
    PRIMARY KEY (`user`),
    KEY `timed_ban_due` (`expires`),
    CHECK (`user`>1),
    CHECK (`issued`>0),
    CHECK (`expires`>`issued` AND `expires`-`issued`<=31536000),
    FOREIGN KEY (`user`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin ROW_FORMAT=DYNAMIC;

-- cx-statement
CREATE TABLE `ip_blocks` (
    `id` BIGINT AUTO_INCREMENT NOT NULL,
    `network` VARCHAR(255) NOT NULL,
    `expires` BIGINT NOT NULL DEFAULT 0,
    `reason` LONGTEXT NOT NULL DEFAULT (''),
    `actor` BIGINT,
    `created` BIGINT NOT NULL,
    PRIMARY KEY (`id`),
    UNIQUE KEY `unique_network` (`network`),
    FOREIGN KEY (`actor`) REFERENCES `users` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin ROW_FORMAT=DYNAMIC;

-- cx-statement
CREATE TABLE `post_image_moderation` (
    `file` BIGINT NOT NULL,
    `hidden` BIGINT NOT NULL,
    `revision` BIGINT NOT NULL,
    `updated` BIGINT NOT NULL,
    PRIMARY KEY (`file`),
    CHECK (`hidden` IN (0,1)),
    CHECK (`revision`>0),
    FOREIGN KEY (`file`) REFERENCES `files` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin ROW_FORMAT=DYNAMIC;

-- cx-statement
CREATE TABLE `rss_imports` (
    `board` BIGINT NOT NULL,
    `digest` VARCHAR(64) NOT NULL,
    `created` BIGINT NOT NULL,
    PRIMARY KEY (`board`, `digest`),
    CHECK (CHAR_LENGTH(`digest`)=64),
    FOREIGN KEY (`board`) REFERENCES `boards` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin ROW_FORMAT=DYNAMIC;

-- cx-statement
CREATE TABLE `rss_schedules` (
    `id` BIGINT AUTO_INCREMENT NOT NULL,
    `source` VARCHAR(255) NOT NULL,
    `fingerprint` LONGTEXT NOT NULL,
    `board` BIGINT NOT NULL,
    `actor` BIGINT NOT NULL,
    `version` BIGINT NOT NULL,
    `hours` BIGINT NOT NULL,
    `due` BIGINT NOT NULL DEFAULT 0,
    `checked` BIGINT NOT NULL DEFAULT 0,
    `result` LONGTEXT NOT NULL DEFAULT ('Waiting'),
    PRIMARY KEY (`id`),
    UNIQUE KEY `unique_source_board` (`source`, `board`),
    CHECK (`hours` IN (1,6,24))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin ROW_FORMAT=DYNAMIC;

-- cx-statement
CREATE TABLE `download_changes` (
    `download` BIGINT NOT NULL,
    `revision` BIGINT NOT NULL,
    `version_edit` BIGINT NOT NULL,
    `details_edit` BIGINT NOT NULL,
    `package_edit` BIGINT NOT NULL,
    `changed` BIGINT NOT NULL,
    PRIMARY KEY (`download`),
    CHECK (`revision`>=1),
    CHECK (`version_edit`>=0),
    CHECK (`details_edit`>=0),
    CHECK (`package_edit`>=0),
    FOREIGN KEY (`download`) REFERENCES `downloads` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin ROW_FORMAT=DYNAMIC;

-- cx-statement
CREATE TABLE `download_follows` (
    `user` BIGINT NOT NULL,
    `download` BIGINT NOT NULL,
    `seen` BIGINT NOT NULL,
    `followed` BIGINT NOT NULL,
    PRIMARY KEY (`user`, `download`),
    KEY `download_follow_listing` (`download`),
    CHECK (`seen`>=0),
    FOREIGN KEY (`user`) REFERENCES `users` (`id`) ON DELETE CASCADE,
    FOREIGN KEY (`download`) REFERENCES `downloads` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin ROW_FORMAT=DYNAMIC;

-- cx-statement
CREATE TABLE `collection_groups` (
    `collection` BIGINT NOT NULL,
    `team` BIGINT NOT NULL,
    PRIMARY KEY (`collection`, `team`),
    FOREIGN KEY (`collection`) REFERENCES `collections` (`id`) ON DELETE CASCADE,
    FOREIGN KEY (`team`) REFERENCES `teams` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin ROW_FORMAT=DYNAMIC;

-- cx-statement
CREATE TABLE `group_limits` (
    `team` BIGINT NOT NULL,
    `upload_mib` BIGINT,
    `downloads` BIGINT,
    `topics` BIGINT,
    `posts` BIGINT,
    `conversations` BIGINT,
    `messages` BIGINT,
    `reports` BIGINT,
    `revision` BIGINT NOT NULL DEFAULT 1,
    PRIMARY KEY (`team`),
    CHECK (`upload_mib` BETWEEN 0 AND 1000000),
    CHECK (`downloads` BETWEEN 0 AND 10000),
    CHECK (`topics` BETWEEN 0 AND 10000),
    CHECK (`posts` BETWEEN 0 AND 10000),
    CHECK (`conversations` BETWEEN 0 AND 10000),
    CHECK (`messages` BETWEEN 0 AND 10000),
    CHECK (`reports` BETWEEN 0 AND 10000),
    CHECK (`revision`>0),
    FOREIGN KEY (`team`) REFERENCES `teams` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin ROW_FORMAT=DYNAMIC;

-- cx-statement
CREATE TABLE `group_download_usage` (
    `day` BIGINT NOT NULL,
    `member` BIGINT NOT NULL,
    `listing` BIGINT NOT NULL,
    PRIMARY KEY (`day`, `member`, `listing`),
    CHECK (`day`>=0),
    FOREIGN KEY (`member`) REFERENCES `users` (`id`) ON DELETE CASCADE,
    FOREIGN KEY (`listing`) REFERENCES `downloads` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin ROW_FORMAT=DYNAMIC;

-- cx-statement
CREATE TABLE `notification_mail` (
    `user` BIGINT NOT NULL,
    `topics` BIGINT NOT NULL,
    `boards` BIGINT NOT NULL,
    `downloads` BIGINT NOT NULL,
    `staff` BIGINT NOT NULL,
    `state` VARCHAR(64) NOT NULL,
    `digest` LONGTEXT,
    `attempts` BIGINT NOT NULL DEFAULT 0,
    `expires` BIGINT NOT NULL DEFAULT 0,
    `due` BIGINT NOT NULL,
    `post_cursor` BIGINT NOT NULL DEFAULT 0,
    `download_cursor` BIGINT NOT NULL DEFAULT 0,
    `counts` LONGTEXT NOT NULL DEFAULT ('{}'),
    PRIMARY KEY (`user`),
    KEY `notification_due` (`state`, `due`),
    CHECK (`topics` IN (0,1)),
    CHECK (`boards` IN (0,1)),
    CHECK (`downloads` IN (0,1)),
    CHECK (`staff` IN (0,1)),
    CHECK (`state` IN ('pending','sent','active')),
    FOREIGN KEY (`user`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin ROW_FORMAT=DYNAMIC;

-- cx-statement
CREATE TABLE `notification_edits` (
    `seq` BIGINT AUTO_INCREMENT NOT NULL,
    `download` BIGINT NOT NULL,
    PRIMARY KEY (`seq`),
    UNIQUE KEY `unique_download` (`download`),
    FOREIGN KEY (`download`) REFERENCES `downloads` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin ROW_FORMAT=DYNAMIC;

-- cx-statement
CREATE TABLE `import_password_sources` (
    `source` VARCHAR(512) NOT NULL,
    `digest` LONGTEXT NOT NULL,
    `prefix` LONGTEXT NOT NULL,
    PRIMARY KEY (`source`),
    FOREIGN KEY (`source`) REFERENCES `imports` (`source`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin ROW_FORMAT=DYNAMIC;

-- cx-statement
CREATE TABLE `import_credentials` (
    `user` BIGINT NOT NULL,
    `version` BIGINT NOT NULL,
    `expires` BIGINT NOT NULL,
    `sealed` LONGTEXT NOT NULL,
    PRIMARY KEY (`user`),
    KEY `pending_password_expiry` (`expires`),
    FOREIGN KEY (`user`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin ROW_FORMAT=DYNAMIC;

-- cx-statement
CREATE TABLE `billing_plans` (
    `id` BIGINT AUTO_INCREMENT NOT NULL,
    `name` LONGTEXT NOT NULL,
    `description` LONGTEXT NOT NULL DEFAULT (''),
    `active` BIGINT NOT NULL DEFAULT 0,
    `price` BIGINT NOT NULL,
    `currency` LONGTEXT NOT NULL,
    `cadence` LONGTEXT NOT NULL,
    `interval_count` BIGINT NOT NULL DEFAULT 1,
    `revision` BIGINT NOT NULL DEFAULT 1,
    `created` BIGINT NOT NULL,
    `updated` BIGINT NOT NULL,
    PRIMARY KEY (`id`),
    CHECK (`active` IN(0,1)),
    CHECK (`price` BETWEEN 30 AND 99999999),
    CHECK (`currency` IN ('USD','GBP','EUR')),
    CHECK (`cadence` IN ('day','week','month','year')),
    CHECK (`interval_count` BETWEEN 1 AND 36)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin ROW_FORMAT=DYNAMIC;

-- cx-statement
CREATE TABLE `billing_customers` (
    `member` BIGINT NOT NULL,
    `mode` VARCHAR(64) NOT NULL,
    `customer` VARCHAR(255),
    `reference` VARCHAR(255) NOT NULL,
    `created` BIGINT NOT NULL,
    PRIMARY KEY (`member`, `mode`),
    UNIQUE KEY `unique_reference` (`reference`),
    UNIQUE KEY `unique_mode_customer` (`mode`, `customer`),
    CHECK (`mode` IN ('test','live')),
    FOREIGN KEY (`member`) REFERENCES `users` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin ROW_FORMAT=DYNAMIC;

-- cx-statement
CREATE TABLE `billing_subscriptions` (
    `id` BIGINT AUTO_INCREMENT NOT NULL,
    `plan` BIGINT NOT NULL,
    `member` BIGINT NOT NULL,
    `mode` VARCHAR(64) NOT NULL,
    `customer` VARCHAR(255) NOT NULL,
    `reference` VARCHAR(255) NOT NULL,
    `name` LONGTEXT NOT NULL,
    `price` BIGINT NOT NULL,
    `currency` LONGTEXT NOT NULL,
    `cadence` LONGTEXT NOT NULL,
    `interval_count` BIGINT NOT NULL,
    `revision` BIGINT NOT NULL,
    `tax_enabled` BIGINT NOT NULL,
    `state` LONGTEXT NOT NULL,
    `checkout` VARCHAR(255),
    `subscription` VARCHAR(255),
    `price_id` LONGTEXT,
    `expires` BIGINT NOT NULL,
    `paid_until` BIGINT NOT NULL DEFAULT 0,
    `period_end` BIGINT NOT NULL DEFAULT 0,
    `cancel_at_period_end` BIGINT NOT NULL DEFAULT 0,
    `last_event` BIGINT NOT NULL DEFAULT 0,
    `created` BIGINT NOT NULL,
    `updated` BIGINT NOT NULL,
    -- NULL leaves inactive rows outside this uniqueness constraint.
    `cx_active` TINYINT GENERATED ALWAYS AS (CASE WHEN `state` NOT IN ('expired','canceled','incomplete_expired') THEN 1 ELSE NULL END) VIRTUAL INVISIBLE,
    PRIMARY KEY (`id`),
    UNIQUE KEY `unique_reference` (`reference`),
    UNIQUE KEY `unique_checkout` (`checkout`),
    UNIQUE KEY `unique_subscription` (`subscription`),
    UNIQUE KEY `billing_open_plan` (`member`, `mode`, `plan`, `cx_active`),
    KEY `billing_list` (`member`, `mode`, `id` DESC),
    CHECK (`mode` IN ('test','live')),
    CHECK (`tax_enabled` IN(0,1)),
    FOREIGN KEY (`plan`) REFERENCES `billing_plans` (`id`),
    FOREIGN KEY (`member`) REFERENCES `users` (`id`),
    FOREIGN KEY (`mode`, `customer`) REFERENCES `billing_customers` (`mode`, `customer`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin ROW_FORMAT=DYNAMIC;

-- cx-statement
CREATE TABLE `billing_invoices` (
    `invoice` VARCHAR(255) NOT NULL,
    `charge` VARCHAR(255),
    `intent` VARCHAR(255),
    `entry` BIGINT NOT NULL,
    `state` LONGTEXT NOT NULL,
    `total` BIGINT NOT NULL,
    `tax` BIGINT NOT NULL DEFAULT 0,
    `currency` LONGTEXT NOT NULL,
    `starts` BIGINT NOT NULL,
    `ends` BIGINT NOT NULL,
    `created` BIGINT NOT NULL,
    `updated` BIGINT NOT NULL,
    PRIMARY KEY (`invoice`),
    UNIQUE KEY `unique_charge` (`charge`),
    UNIQUE KEY `unique_intent` (`intent`),
    KEY `billing_history` (`entry`, `created` DESC),
    FOREIGN KEY (`entry`) REFERENCES `billing_subscriptions` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin ROW_FORMAT=DYNAMIC;

-- cx-statement
CREATE TABLE `billing_events` (
    `event` VARCHAR(255) NOT NULL,
    `entry` BIGINT NOT NULL,
    `kind` LONGTEXT NOT NULL,
    `created` BIGINT NOT NULL,
    `processed` BIGINT NOT NULL,
    -- A stable arrival sequence for detecting simultaneous webhook deliveries.
    `cx_sequence` BIGINT NOT NULL AUTO_INCREMENT INVISIBLE,
    PRIMARY KEY (`event`),
    UNIQUE KEY `event_sequence` (`cx_sequence`),
    KEY `billing_event_entry` (`entry`),
    FOREIGN KEY (`entry`) REFERENCES `billing_subscriptions` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin ROW_FORMAT=DYNAMIC;

-- cx-statement
CREATE TABLE `profile_identity` (
    `member` BIGINT NOT NULL,
    `avatar_file` BIGINT,
    `avatar_override` BIGINT NOT NULL DEFAULT 0,
    `signature` LONGTEXT NOT NULL DEFAULT (''),
    `signature_visible` BIGINT NOT NULL DEFAULT 0,
    `show_signatures` BIGINT NOT NULL DEFAULT 1,
    `legacy_reviewed` BIGINT NOT NULL DEFAULT 0,
    `revision` BIGINT NOT NULL DEFAULT 0,
    PRIMARY KEY (`member`),
    UNIQUE KEY `unique_avatar_file` (`avatar_file`),
    CHECK (`avatar_override` IN (0,1)),
    CHECK (CHAR_LENGTH(`signature`)<=300),
    CHECK (`signature_visible` IN (0,1)),
    CHECK (`show_signatures` IN (0,1)),
    CHECK (`legacy_reviewed` IN (0,1)),
    CHECK (`revision`>=0),
    FOREIGN KEY (`member`) REFERENCES `users` (`id`) ON DELETE CASCADE,
    FOREIGN KEY (`avatar_file`) REFERENCES `files` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin ROW_FORMAT=DYNAMIC;

-- cx-statement
CREATE TABLE `shop_paypal` (
    `id` BIGINT AUTO_INCREMENT NOT NULL,
    `order_id` BIGINT NOT NULL,
    `member` BIGINT NOT NULL,
    `mode` VARCHAR(64) NOT NULL,
    `merchant` LONGTEXT NOT NULL,
    `state` LONGTEXT NOT NULL,
    `amount` BIGINT NOT NULL,
    `currency` LONGTEXT NOT NULL,
    `reference` VARCHAR(255) NOT NULL,
    `checkout` VARCHAR(255),
    `intent` VARCHAR(255),
    `paid_total` BIGINT,
    `expires` BIGINT NOT NULL DEFAULT 0,
    `created` BIGINT NOT NULL,
    `updated` BIGINT NOT NULL,
    -- NULL leaves inactive rows outside this uniqueness constraint.
    `cx_active` TINYINT GENERATED ALWAYS AS (CASE WHEN `state`<>'expired' THEN 1 ELSE NULL END) VIRTUAL INVISIBLE,
    PRIMARY KEY (`id`),
    UNIQUE KEY `unique_reference` (`reference`),
    UNIQUE KEY `unique_mode_checkout` (`mode`, `checkout`),
    UNIQUE KEY `unique_mode_intent` (`mode`, `intent`),
    KEY `paypal_orders` (`order_id`, `id` DESC),
    UNIQUE KEY `paypal_current` (`order_id`, `cx_active`),
    CHECK (`mode` IN ('sandbox','live')),
    CHECK (`state` IN ('ready','starting','open','capturing','pending','expired','paid','review')),
    CHECK (`amount` BETWEEN 1 AND 99999999),
    CHECK (`currency` IN ('USD','GBP','EUR')),
    CHECK (`paid_total` IS NULL OR `paid_total`=`amount`),
    FOREIGN KEY (`order_id`) REFERENCES `shop_orders` (`id`),
    FOREIGN KEY (`member`) REFERENCES `users` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin ROW_FORMAT=DYNAMIC;

-- cx-statement
CREATE TABLE `shop_paypal_events` (
    `mode` VARCHAR(64) NOT NULL,
    `event` VARCHAR(255) NOT NULL,
    `payment` BIGINT NOT NULL,
    `kind` LONGTEXT NOT NULL,
    `processed` BIGINT NOT NULL,
    PRIMARY KEY (`mode`, `event`, `payment`),
    FOREIGN KEY (`payment`) REFERENCES `shop_paypal` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin ROW_FORMAT=DYNAMIC;

-- cx-statement
CREATE TABLE `commerce_history` (
    `id` BIGINT AUTO_INCREMENT NOT NULL,
    `kind` VARCHAR(32) NOT NULL,
    `source_id` BIGINT NOT NULL,
    `part` BIGINT NOT NULL DEFAULT 0,
    `source_member` BIGINT,
    `member` BIGINT,
    `product` BIGINT,
    `invoice_id` BIGINT,
    `purchase_id` BIGINT,
    `product_id` BIGINT,
    `goal_id` BIGINT,
    `label` LONGTEXT NOT NULL DEFAULT (''),
    `status` LONGTEXT NOT NULL DEFAULT (''),
    `currency` LONGTEXT NOT NULL DEFAULT (''),
    `amount` LONGTEXT,
    `tax` LONGTEXT,
    `refunded` LONGTEXT,
    `discount` LONGTEXT,
    `credit` LONGTEXT,
    `quantity` BIGINT,
    `created` BIGINT NOT NULL DEFAULT 0,
    `paid` BIGINT,
    `expires` BIGINT,
    PRIMARY KEY (`id`),
    UNIQUE KEY `unique_kind_source_id_part` (`kind`, `source_id`, `part`),
    KEY `commerce_history_member` (`member`, `created` DESC, `id` DESC),
    KEY `commerce_history_source` (`source_member`, `id`),
    KEY `commerce_history_invoice` (`invoice_id`),
    KEY `commerce_history_purchase` (`purchase_id`),
    KEY `commerce_history_product` (`product`),
    CHECK (`kind` IN ('customer','spend','invoice','item','transaction','purchase','donation','goal')),
    CHECK (`source_id`>0),
    CHECK (`part`>=0),
    FOREIGN KEY (`member`) REFERENCES `users` (`id`) ON DELETE SET NULL,
    FOREIGN KEY (`product`) REFERENCES `shop_products` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin ROW_FORMAT=DYNAMIC;

-- cx-statement
CREATE TABLE `donation_settings` (
    `id` BIGINT NOT NULL,
    `enabled` BIGINT NOT NULL DEFAULT 0,
    `title` LONGTEXT NOT NULL DEFAULT ('Donate'),
    `message` LONGTEXT NOT NULL DEFAULT (''),
    `currency` LONGTEXT NOT NULL DEFAULT ('USD'),
    `goal` BIGINT NOT NULL DEFAULT 0,
    `campaign` BIGINT NOT NULL DEFAULT 1,
    `revision` BIGINT NOT NULL DEFAULT 1,
    PRIMARY KEY (`id`),
    CHECK (`id`=1),
    CHECK (`enabled` IN (0,1)),
    CHECK (`currency` IN ('USD','GBP','EUR')),
    CHECK (`goal` BETWEEN 0 AND 9999999999)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin ROW_FORMAT=DYNAMIC;

-- cx-statement
CREATE TABLE `donation_products` (
    `product` BIGINT NOT NULL,
    `revision` BIGINT NOT NULL,
    PRIMARY KEY (`product`),
    FOREIGN KEY (`product`) REFERENCES `shop_products` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin ROW_FORMAT=DYNAMIC;

-- cx-statement
CREATE TABLE `donation_plans` (
    `plan` BIGINT NOT NULL,
    `revision` BIGINT NOT NULL,
    PRIMARY KEY (`plan`),
    FOREIGN KEY (`plan`) REFERENCES `billing_plans` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin ROW_FORMAT=DYNAMIC;

-- cx-statement
CREATE TABLE `donation_items` (
    `item` BIGINT NOT NULL,
    `campaign` BIGINT NOT NULL,
    PRIMARY KEY (`item`),
    KEY `donations_campaign` (`campaign`),
    FOREIGN KEY (`item`) REFERENCES `shop_items` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin ROW_FORMAT=DYNAMIC;

-- cx-statement
INSERT INTO `settings` (`name`, `value`) VALUES
    ('default_theme', '1');

-- cx-statement
INSERT INTO `themes` (`id`, `name`, `enabled`, `revision`, `palette`) VALUES
    (1, 'Original', 1, 1, '{}'),
    (2, 'Classic', 1, 1, '{}'),
    (3, 'Midnight', 1, 1, '{}');

-- cx-statement
INSERT INTO `theme_fields` (`theme`, `name`, `value`) VALUES
    (1, 'layout', 'classic'),
    (2, 'layout', 'classic'),
    (3, 'layout', 'midnight');

-- cx-statement
INSERT INTO `storage_budget` (`id`, `daily_mib`, `total_mib`, `database_bytes`, `folder_bytes`, `gallery_bytes`) VALUES
    (1, 50, 10240, 0, 0, 0);

-- cx-statement
INSERT INTO `blog_categories` (`id`, `name`, `description`, `access`, `locked`, `revision`, `source_id`) VALUES
    (1, 'General', '', 'public', 0, 1, NULL);

-- cx-statement
INSERT INTO `achievement_ranks` (`id`, `title`, `points`, `enabled`, `source_id`, `revision`) VALUES
    (1, 'Newcomer', 0, 1, NULL, 1),
    (2, 'Contributor', 25, 1, NULL, 1),
    (3, 'Regular', 100, 1, NULL, 1),
    (4, 'Veteran', 500, 1, NULL, 1),
    (5, 'Community expert', 2000, 1, NULL, 1);

-- cx-statement
INSERT INTO `achievement_badges` (`id`, `title`, `description`, `metric`, `target`, `enabled`, `source_id`, `revision`) VALUES
    (1, 'First post', 'Publish a post in a public forum.', 'posts', 1, 1, NULL, 1),
    (2, 'Conversation starter', 'Contribute 25 public posts.', 'posts', 25, 1, NULL, 1),
    (3, 'Helping hand', 'Have a public post selected as an answer.', 'answers', 1, 1, NULL, 1),
    (4, 'Appreciated', 'Receive 10 reactions on public posts.', 'likes', 10, 1, NULL, 1),
    (5, 'Century', 'Earn 100 public points.', 'points', 100, 1, NULL, 1);

-- cx-statement
INSERT INTO `donation_settings` (`id`, `enabled`, `title`, `message`, `currency`, `goal`, `campaign`, `revision`) VALUES
    (1, 0, 'Donate', '', 'USD', 0, 1, 1);

-- cx-statement
-- Authorizations, timers and email delivery consent must follow account changes.
CREATE TRIGGER `account_access_changed` AFTER UPDATE ON `users` FOR EACH ROW
BEGIN
    IF NOT (CAST(NEW.`email` AS BINARY) <=> CAST(OLD.`email` AS BINARY))
        OR NEW.`blocked` <> OLD.`blocked` OR NEW.`role` <> OLD.`role` OR NEW.`version` <> OLD.`version` THEN
        DELETE FROM `notification_mail` WHERE `user` = OLD.`id`;
        DELETE FROM `import_credentials` WHERE `user` = OLD.`id`;
    ELSEIF NOT (CAST(NEW.`password` AS BINARY) <=> CAST(OLD.`password` AS BINARY)) THEN
        DELETE FROM `import_credentials` WHERE `user` = OLD.`id`;
    END IF;
    IF NEW.`blocked` <> OLD.`blocked` OR NEW.`role` = 'admin' THEN
        DELETE FROM `timed_bans` WHERE `user` = NEW.`id`;
    END IF;
END;

-- cx-statement
CREATE TRIGGER `revoke_import_on_mfa` AFTER INSERT ON `two_step` FOR EACH ROW
    DELETE FROM `import_credentials` WHERE `user` = NEW.`user`;

-- cx-statement
-- One monotonic cursor per edited download, regardless of follower count.
CREATE TRIGGER `notification_new_edit` AFTER INSERT ON `download_changes` FOR EACH ROW
BEGIN
    DELETE FROM `notification_edits` WHERE `download` = NEW.`download`;
    INSERT INTO `notification_edits` (`download`) VALUES (NEW.`download`);
END;

-- cx-statement
CREATE TRIGGER `notification_next_edit` AFTER UPDATE ON `download_changes` FOR EACH ROW
BEGIN
    IF NEW.`revision` > OLD.`revision` THEN
        DELETE FROM `notification_edits` WHERE `download` = NEW.`download`;
        INSERT INTO `notification_edits` (`download`) VALUES (NEW.`download`);
    END IF;
END;

-- cx-statement
-- Materialize campaign attribution once at the time of purchase.
CREATE TRIGGER `donation_attribution` AFTER INSERT ON `shop_items` FOR EACH ROW
BEGIN
    IF NEW.`days` = 0 AND NEW.`price` > 0 THEN
        INSERT INTO `donation_items` (`item`, `campaign`)
        SELECT NEW.`id`, d.`campaign` FROM `donation_settings` d
            JOIN `donation_products` s ON s.`product`=NEW.`product`
            JOIN `shop_products` p ON p.`id`=s.`product` AND p.`revision`=s.`revision`
            JOIN `shop_orders` o ON o.`id`=NEW.`order_id`
        WHERE d.`enabled`=1 AND o.`state`='submitted' AND o.`currency`=d.`currency`
            AND p.`access` IN ('public','members') AND p.`currency`=d.`currency`
            AND p.`days`=0 AND p.`price`=NEW.`price`;
    END IF;
END;

-- cx-statement
-- MySQL disallows a CHECK on an avatar reference with ON DELETE SET NULL.
CREATE TRIGGER `validate_avatar_insert` BEFORE INSERT ON `profile_identity` FOR EACH ROW
BEGIN
    IF NEW.`avatar_file` IS NOT NULL AND NEW.`avatar_override` <> 1 THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='An avatar file must override the inherited avatar';
    END IF;
END;

-- cx-statement
-- MySQL disallows a CHECK on an avatar reference with ON DELETE SET NULL.
CREATE TRIGGER `validate_avatar_update` BEFORE UPDATE ON `profile_identity` FOR EACH ROW
BEGIN
    IF NEW.`avatar_file` IS NOT NULL AND NEW.`avatar_override` <> 1 THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='An avatar file must override the inherited avatar';
    END IF;
END;

-- cx-statement
-- Shared objects count once. Folder files and gallery renditions have their own budgets.
CREATE TRIGGER `storage_file_resize` AFTER UPDATE ON `files` FOR EACH ROW
BEGIN
    IF NEW.`bytes` <> OLD.`bytes` AND EXISTS (SELECT 1 FROM `native_files` WHERE `file`=NEW.`id`) THEN
        UPDATE `storage_budget` SET `folder_bytes`=`folder_bytes`+NEW.`bytes`-OLD.`bytes` WHERE `id`=1;
    END IF;
END;

-- cx-statement
CREATE TRIGGER `storage_objects_add` AFTER INSERT ON `objects` FOR EACH ROW
    UPDATE `storage_budget` SET `database_bytes`=`database_bytes`+NEW.`bytes` WHERE `id`=1;

-- cx-statement
CREATE TRIGGER `storage_objects_remove` AFTER DELETE ON `objects` FOR EACH ROW
    UPDATE `storage_budget` SET `database_bytes`=`database_bytes`-OLD.`bytes` WHERE `id`=1;

-- cx-statement
CREATE TRIGGER `storage_objects_resize` AFTER UPDATE ON `objects` FOR EACH ROW
BEGIN
    IF NEW.`bytes` <> OLD.`bytes` THEN
        UPDATE `storage_budget` SET `database_bytes`=`database_bytes`+NEW.`bytes`-OLD.`bytes` WHERE `id`=1;
    END IF;
END;

-- cx-statement
CREATE TRIGGER `storage_native_files_add` AFTER INSERT ON `native_files` FOR EACH ROW
    UPDATE `storage_budget` SET `folder_bytes`=`folder_bytes`+(SELECT `bytes` FROM `files` WHERE `id`=NEW.`file`) WHERE `id`=1;

-- cx-statement
CREATE TRIGGER `storage_native_files_remove` AFTER DELETE ON `native_files` FOR EACH ROW
    UPDATE `storage_budget` SET `folder_bytes`=`folder_bytes`-(SELECT `bytes` FROM `files` WHERE `id`=OLD.`file`) WHERE `id`=1;

-- cx-statement
CREATE TRIGGER `storage_native_files_resize` AFTER UPDATE ON `native_files` FOR EACH ROW
BEGIN
    IF NEW.`file` <> OLD.`file` THEN
        UPDATE `storage_budget` SET `folder_bytes`=`folder_bytes`+(SELECT `bytes` FROM `files` WHERE `id`=NEW.`file`)-(SELECT `bytes` FROM `files` WHERE `id`=OLD.`file`) WHERE `id`=1;
    END IF;
END;

-- cx-statement
CREATE TRIGGER `storage_gallery_images_add` AFTER INSERT ON `gallery_images` FOR EACH ROW
    UPDATE `storage_budget` SET `gallery_bytes`=`gallery_bytes`+(NEW.`bytes`+OCTET_LENGTH(NEW.`thumb`)) WHERE `id`=1;

-- cx-statement
CREATE TRIGGER `storage_gallery_images_remove` AFTER DELETE ON `gallery_images` FOR EACH ROW
    UPDATE `storage_budget` SET `gallery_bytes`=`gallery_bytes`-(OLD.`bytes`+OCTET_LENGTH(OLD.`thumb`)) WHERE `id`=1;

-- cx-statement
CREATE TRIGGER `storage_gallery_images_resize` AFTER UPDATE ON `gallery_images` FOR EACH ROW
BEGIN
    IF NEW.`bytes` <> OLD.`bytes` OR OCTET_LENGTH(NEW.`thumb`) <> OCTET_LENGTH(OLD.`thumb`) THEN
        UPDATE `storage_budget` SET `gallery_bytes`=`gallery_bytes`+(NEW.`bytes`+OCTET_LENGTH(NEW.`thumb`))-(OLD.`bytes`+OCTET_LENGTH(OLD.`thumb`)) WHERE `id`=1;
    END IF;
END;

-- cx-statement
-- download receipts for schema 21
CREATE TABLE download_receipts (
    id BIGINT AUTO_INCREMENT PRIMARY KEY,
    listing BIGINT NOT NULL,
    reader_id BIGINT NOT NULL,
    recorded BIGINT NOT NULL,
    handoff INTEGER NOT NULL CHECK (handoff IN (0,1)),
    FOREIGN KEY (listing) REFERENCES downloads(id) ON DELETE CASCADE,
    FOREIGN KEY (reader_id) REFERENCES users(id) ON DELETE CASCADE,
    KEY receipts_by_listing (listing,recorded),
    KEY receipts_by_date (recorded),
    KEY receipts_by_member (reader_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;
