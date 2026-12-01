-- Log of changes made to Promoter ads, written by Ad::logAdChange().
--
-- The original table, from before d5d8b7a dropped it from the install file,
-- plus the four columns that the pr_ad_log.patch.* files added later.

CREATE TABLE IF NOT EXISTS /*_*/pr_ad_log (
  adlog_id int(10) unsigned NOT NULL PRIMARY KEY AUTO_INCREMENT,
  adlog_timestamp binary(14) NOT NULL,
  adlog_user_id int(10) unsigned NOT NULL,
  adlog_action enum('created','modified','removed') NOT NULL DEFAULT 'modified',
  adlog_ad_id int(10) unsigned NOT NULL,
  adlog_ad_name varchar(255) DEFAULT NULL,
  adlog_begin_anon tinyint(1) DEFAULT NULL,
  adlog_end_anon tinyint(1) DEFAULT NULL,
  adlog_begin_user tinyint(1) DEFAULT NULL,
  adlog_end_user tinyint(1) DEFAULT NULL,
  adlog_content_change tinyint(1) DEFAULT '0',
  adlog_begin_archived tinyint(1) DEFAULT NULL,
  adlog_end_archived tinyint(1) DEFAULT NULL,
  adlog_begin_preview_sandbox tinyint(1) DEFAULT NULL,
  adlog_end_preview_sandbox tinyint(1) DEFAULT NULL,
  adlog_begin_controller_mixin varbinary(4096) DEFAULT NULL,
  adlog_end_controller_mixin varbinary(4096) DEFAULT NULL,
  adlog_begin_new tinyint(1) DEFAULT NULL,
  adlog_end_new tinyint(1) DEFAULT NULL,
  adlog_begin_active tinyint(1) DEFAULT NULL,
  adlog_end_active tinyint(1) DEFAULT NULL
) /*$wgDBTableOptions*/;
CREATE INDEX /*i*/adlog_timestamp ON /*_*/pr_ad_log (adlog_timestamp);
CREATE INDEX /*i*/adlog_user_id ON /*_*/pr_ad_log (adlog_user_id, adlog_timestamp);
CREATE INDEX /*i*/adlog_ad_id ON /*_*/pr_ad_log (adlog_ad_id, adlog_timestamp);
