<?php
/**
 * NBT_Rest_Controller のテスト
 *
 * @package NExT_Block_Transporter
 */

/**
 * REST APIエンドポイントの権限チェックのテストクラス
 */
class NBT_Rest_Controller_Test extends WP_UnitTestCase {

	/**
	 * 各テスト前にRESTサーバーを初期化してルートを登録する
	 *
	 * @return void
	 */
	public function set_up() {
		parent::set_up();

		global $wp_rest_server;
		$wp_rest_server = new WP_REST_Server(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- テスト用RESTサーバーの初期化のため。
		do_action( 'rest_api_init', $wp_rest_server );
	}

	/**
	 * 各テスト後にRESTサーバーを破棄する
	 *
	 * @return void
	 */
	public function tear_down() {
		global $wp_rest_server;
		$wp_rest_server = null; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- テスト用RESTサーバーの破棄のため。

		// エクスポートで生成されたZIPを削除する。
		foreach ( (array) glob( NBT_FS::get_tmp_dir() . 'nbt-package-*.zip' ) as $zip ) {
			wp_delete_file( $zip );
		}

		parent::tear_down();
	}

	/**
	 * インポート系エンドポイントは upload_files 権限を要求し、エクスポートは edit_posts で利用できることを確認する
	 *
	 * @return void
	 */
	public function test_import_routes_require_upload_files_capability() {
		$test_cases = array(
			array(
				'test_condition_name' => '未ログインの場合 => 401',
				'role'                => null,
				'import_status'       => 401,
			),
			array(
				'test_condition_name' => '投稿者(contributor: upload_files無し)の場合 => 403',
				'role'                => 'contributor',
				'import_status'       => 403,
			),
			array(
				'test_condition_name' => '作成者(author: upload_files有り)の場合 => 権限チェックを通過(ファイル無しのため400)',
				'role'                => 'author',
				'import_status'       => 400,
			),
		);

		foreach ( $test_cases as $case ) {
			wp_set_current_user( $case['role'] ? self::factory()->user->create( array( 'role' => $case['role'] ) ) : 0 );

			$start = rest_do_request( new WP_REST_Request( 'POST', '/' . NBT_REST_NAMESPACE . '/import/start' ) );
			$this->assertSame( $case['import_status'], $start->get_status(), 'import/start: ' . $case['test_condition_name'] );

			foreach ( array( 'process-next', 'finish' ) as $route ) {
				$request = new WP_REST_Request( 'POST', '/' . NBT_REST_NAMESPACE . '/import/' . $route );
				$request->set_param( 'session_id', str_repeat( 'a', 20 ) );
				$response = rest_do_request( $request );

				// 権限を通過した場合は存在しないセッションとして404になる。
				$expected = 400 === $case['import_status'] ? 404 : $case['import_status'];
				$this->assertSame( $expected, $response->get_status(), "import/{$route}: " . $case['test_condition_name'] );
			}
		}

		// エクスポートは従来どおり投稿者(edit_posts)でも利用できること。
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'contributor' ) ) );
		$request = new WP_REST_Request( 'POST', '/' . NBT_REST_NAMESPACE . '/export' );
		$request->set_param( 'block_markup', '<!-- wp:paragraph --><p>hi</p><!-- /wp:paragraph -->' );
		$this->assertSame( 200, rest_do_request( $request )->get_status(), 'export: 投稿者の場合 => 200' );
	}
}
