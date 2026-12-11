<?php
/**
 * PHPStan用ブートストラップ
 *
 * メインファイルで define() しているプラグイン定数を解析時に解決できるよう定義する。
 *
 * @package NExT_Block_Transporter
 */

define( 'NBT_VERSION', '0.0.0' );
define( 'NBT_PLUGIN_FILE', __FILE__ );
define( 'NBT_PLUGIN_DIR', __DIR__ . '/' );
define( 'NBT_PLUGIN_URL', 'https://example.org/' );
define( 'NBT_REST_NAMESPACE', 'next-block-transporter/v1' );
define( 'NBT_CLEANUP_HOOK', 'nbt_cleanup_tmp' );
