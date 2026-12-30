<?php
/**
 * NBT_Export のテスト
 *
 * エクスポート時のファイル解決が、uploads配下の非公開ファイルや閲覧権限の無い
 * 添付ファイルを持ち出せないことを検証する。
 *
 * @package NExT_Block_Transporter
 */

/**
 * NBT_Export::build_package() のセキュリティ境界のテストクラス
 */
class NBT_Export_Test extends WP_UnitTestCase {

	/**
	 * テストで作成したファイルの絶対パス(tearDownで削除する)
	 *
	 * @var string[]
	 */
	private $created_files = array();

	/**
	 * テストで作成した添付ファイルID(tearDownで実体ファイルごと削除する)
	 *
	 * @var int[]
	 */
	private $created_attachment_ids = array();

	/**
	 * 各テスト後に、作成したファイル・添付ファイル・一時作業フォルダの中身を削除する
	 *
	 * @return void
	 */
	public function tear_down() {
		foreach ( $this->created_attachment_ids as $attachment_id ) {
			wp_delete_attachment( $attachment_id, true );
		}
		$this->created_attachment_ids = array();

		foreach ( $this->created_files as $file ) {
			if ( file_exists( $file ) ) {
				wp_delete_file( $file );
			}
		}
		$this->created_files = array();

		$tmp_dir = NBT_FS::get_tmp_dir();
		foreach ( array_diff( (array) scandir( $tmp_dir ), array( '.', '..', 'index.php', '.htaccess' ) ) as $entry ) {
			$path = $tmp_dir . $entry;
			if ( is_dir( $path ) ) {
				NBT_FS::delete_dir( $path );
			} else {
				wp_delete_file( $path );
			}
		}

		parent::tear_down();
	}

	/**
	 * Uploads配下の指定相対パスへファイルを置き、そのURLを返す
	 *
	 * @param string $relative uploadsからの相対パス。
	 * @param string $content  書き込む内容。
	 * @return string ファイルのURL
	 */
	private function put_upload_file( $relative, $content ) {
		$upload_dir = wp_upload_dir();
		$path       = trailingslashit( $upload_dir['basedir'] ) . $relative;
		wp_mkdir_p( dirname( $path ) );
		file_put_contents( $path, $content ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_put_contents_file_put_contents, WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		$this->created_files[] = $path;

		return trailingslashit( $upload_dir['baseurl'] ) . $relative;
	}

	/**
	 * 指定URLを参照するimageブロックをエクスポートし、manifestのmedia[]とZIP内エントリ名一覧を返す
	 *
	 * @param string $url         画像URL。
	 * @param int    $attachment_id wp-image-{id} として埋め込む添付ID(0なら埋め込まない)。
	 * @return array{media:array, entries:string[]}
	 */
	private function export_image( $url, $attachment_id = 0 ) {
		$class  = $attachment_id ? ' class="wp-image-' . $attachment_id . '"' : '';
		$attrs  = $attachment_id ? '{"id":' . $attachment_id . '}' : '{}';
		$markup = '<!-- wp:image ' . $attrs . ' --><figure class="wp-block-image"><img src="' . esc_url( $url ) . '"' . $class . '/></figure><!-- /wp:image -->';

		$package = ( new NBT_Export() )->build_package( $markup );
		$this->assertIsArray( $package, '前提: パッケージを生成できること' );

		$zip = new ZipArchive();
		$this->assertTrue( true === $zip->open( $package['zip_path'] ) );
		$manifest = json_decode( $zip->getFromName( 'manifest.json' ), true );
		$entries  = array();
		for ( $i = 0; $i < $zip->numFiles; $i++ ) {
			$entries[] = $zip->getNameIndex( $i );
		}
		$zip->close();

		return array(
			'media'   => $manifest['media'],
			'entries' => $entries,
		);
	}

	/**
	 * メディアライブラリ外のuploads配下ファイルは、実内容が画像のものだけを持ち出せることを確認する
	 *
	 * (他プラグインのログ・バックアップ・保護されたダウンロード商品等の持ち出し防止)
	 *
	 * @return void
	 */
	public function test_export_only_packs_real_images_outside_media_library() {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'contributor' ) ) );

		$jpeg       = file_get_contents( DIR_TESTDATA . '/images/canola.jpg' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		$test_cases = array(
			array(
				'test_condition_name' => 'ログファイルの場合 => 持ち出せない',
				'relative'            => 'nbt-test-private/secret.log',
				'content'             => 'secret',
				'expected_resolved'   => false,
			),
			array(
				'test_condition_name' => 'ZIPアーカイブの場合 => 持ち出せない',
				'relative'            => 'nbt-test-private/backup.zip',
				'content'             => "PK\x03\x04secret",
				'expected_resolved'   => false,
			),
			array(
				'test_condition_name' => '拡張子だけ画像で中身がテキストの場合 => 持ち出せない',
				'relative'            => 'nbt-test-private/fake.jpg',
				'content'             => 'secret',
				'expected_resolved'   => false,
			),
			array(
				'test_condition_name' => '一時作業フォルダ内の画像の場合 => 持ち出せない',
				'relative'            => NBT_FS::TMP_DIRNAME . '/other-user.jpg',
				'content'             => $jpeg,
				'expected_resolved'   => false,
			),
			array(
				'test_condition_name' => 'メディアライブラリ外でも実内容が画像の場合 => 持ち出せる(従来どおり)',
				'relative'            => 'nbt-test-public/real.jpg',
				'content'             => $jpeg,
				'expected_resolved'   => true,
			),
		);

		foreach ( $test_cases as $case ) {
			$url    = $this->put_upload_file( $case['relative'], $case['content'] );
			$result = $this->export_image( $url );

			$this->assertCount( 1, $result['media'], $case['test_condition_name'] );
			$this->assertSame( $case['expected_resolved'], $result['media'][0]['resolved'], $case['test_condition_name'] );
			$media_entries = preg_grep( '#^media/#', $result['entries'] );
			$this->assertCount( $case['expected_resolved'] ? 1 : 0, $media_entries, $case['test_condition_name'] . '(ZIP内の実体)' );
		}
	}

	/**
	 * URLに `../` を含めてuploads外のファイルを指す場合は持ち出せないことを確認する
	 *
	 * @return void
	 */
	public function test_export_rejects_path_traversal_url() {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'contributor' ) ) );

		$upload_dir = wp_upload_dir();
		foreach ( array( '/../../wp-config.php', '/%2e%2e/%2e%2e/wp-config.php' ) as $suffix ) {
			$result = $this->export_image( $upload_dir['baseurl'] . $suffix );
			$this->assertFalse( $result['media'][0]['resolved'], "{$suffix} => 持ち出せないこと" );
		}
	}

	/**
	 * 閲覧権限の無い添付ファイル(他人の非公開投稿に添付されたメディア)はIDを指定しても持ち出せず、
	 * 閲覧権限のあるユーザーは持ち出せることを確認する
	 *
	 * @return void
	 */
	public function test_export_respects_attachment_read_permission() {
		$owner        = self::factory()->user->create( array( 'role' => 'editor' ) );
		$private_post = self::factory()->post->create(
			array(
				'post_status' => 'private',
				'post_author' => $owner,
			)
		);
		$attachment   = self::factory()->attachment->create_upload_object( DIR_TESTDATA . '/images/canola.jpg', $private_post );

		$this->created_attachment_ids[] = $attachment;
		$url                            = wp_get_attachment_url( $attachment );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'contributor' ) ) );
		$denied = $this->export_image( $url, $attachment );
		$this->assertFalse( $denied['media'][0]['resolved'], '閲覧権限の無い投稿者の場合 => 持ち出せないこと' );
		$this->assertCount( 0, preg_grep( '#^media/#', $denied['entries'] ), '閲覧権限の無い投稿者の場合 => ZIPに実体が入らないこと' );

		wp_set_current_user( $owner );
		$allowed = $this->export_image( $url, $attachment );
		$this->assertTrue( $allowed['media'][0]['resolved'], '閲覧権限のある所有者の場合 => 持ち出せること' );
	}

	/**
	 * 閲覧権限の無い添付ファイルの縮小版URLを、添付IDを付けずに指定しても持ち出せないことを確認する
	 *
	 * (縮小版URLは attachment_url_to_postid() で添付IDに解決できず、URLフォールバック経由で
	 * read_post 判定を迂回できてしまう問題の回帰テスト)
	 *
	 * @return void
	 */
	public function test_export_respects_read_permission_for_sized_url_without_id() {
		$owner        = self::factory()->user->create( array( 'role' => 'editor' ) );
		$private_post = self::factory()->post->create(
			array(
				'post_status' => 'private',
				'post_author' => $owner,
			)
		);
		$attachment   = self::factory()->attachment->create_upload_object( DIR_TESTDATA . '/images/canola.jpg', $private_post );

		$this->created_attachment_ids[] = $attachment;

		$meta = wp_get_attachment_metadata( $attachment );
		$this->assertIsArray( $meta, '前提: 添付メタデータがあること' );
		$this->assertNotEmpty( $meta['sizes']['thumbnail']['file'], '前提: 縮小版が生成されていること' );

		$full_url  = wp_get_attachment_url( $attachment );
		$sized_url = trailingslashit( dirname( $full_url ) ) . $meta['sizes']['thumbnail']['file'];
		$this->assertSame( 0, attachment_url_to_postid( $sized_url ), '前提: 縮小版URLは添付IDに解決されないこと' );

		// 同じフォルダにある、語幹だけが共通するメディアライブラリ外の画像(持ち主の添付ファイルが無い)。
		$upload_dir    = wp_upload_dir();
		$attached_file = (string) get_post_meta( $attachment, '_wp_attached_file', true );
		$unrelated_rel = trailingslashit( dirname( $attached_file ) ) . pathinfo( $attached_file, PATHINFO_FILENAME ) . '-unrelated.jpg';
		$unrelated_url = $this->put_upload_file( $unrelated_rel, (string) file_get_contents( DIR_TESTDATA . '/images/canola.jpg' ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		$this->assertStringStartsWith( $upload_dir['baseurl'], $unrelated_url, '前提: uploads配下のURLであること' );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'contributor' ) ) );

		$denied = $this->export_image( $sized_url );
		$this->assertFalse( $denied['media'][0]['resolved'], '閲覧権限の無い投稿者が縮小版URLを指定した場合 => 持ち出せないこと' );
		$this->assertCount( 0, preg_grep( '#^media/#', $denied['entries'] ), '閲覧権限の無い投稿者が縮小版URLを指定した場合 => ZIPに実体が入らないこと' );

		$unrelated = $this->export_image( $unrelated_url );
		$this->assertTrue( $unrelated['media'][0]['resolved'], '語幹だけが共通する無関係な画像の場合 => 従来どおり持ち出せること' );

		wp_set_current_user( $owner );
		$allowed = $this->export_image( $sized_url );
		$this->assertTrue( $allowed['media'][0]['resolved'], '閲覧権限のある所有者が縮小版URLを指定した場合 => 持ち出せること' );
	}
}
