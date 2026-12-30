<?php
/**
 * ブロックのエクスポート処理
 *
 * 選択されたブロックのシリアライズ済みマークアップを受け取り、
 * 中に含まれる画像(URL / attachment ID)を検出してファイル本体を集め、
 * manifest.json + media/ を含むZIPを生成する。
 * (フォルダ名はPDF・動画など画像以外のメディア対応を見据えて media/ とする)
 *
 * @package NExT_Block_Transporter
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * エクスポート処理を担うクラス
 */
class NBT_Export {

	/**
	 * ブロックマークアップからエクスポート用ZIPを生成する
	 *
	 * @param string $block_markup シリアライズ済みブロックHTML(複数ブロック可)。
	 * @return array{zip_path:string, zip_url:string, filename:string}|WP_Error
	 */
	public function build_package( $block_markup ) {
		// 画像点数・ファイルサイズによってはZIP圧縮(close()時)に時間がかかるため、
		// 遅い/リソース制限の厳しいサーバーでもタイムアウトしにくいよう緩和しておく。
		NBT_FS::raise_processing_limits();

		$images = $this->extract_images_from_markup( $block_markup );

		// 生成のたびに期限切れの一時ファイルを掃除しておく(cronが動かない環境の保険)。
		NBT_FS::cleanup_expired();

		$upload_dir = wp_upload_dir();
		$tmp_dir    = NBT_FS::get_tmp_dir();

		// ファイル名は推測困難な長いトークンで生成し、URL列挙による第三者ダウンロードを防ぐ。
		$filename = 'nbt-package-' . gmdate( 'Ymd-His' ) . '-' . wp_generate_password( 20, false ) . '.zip';
		$zip_path = $tmp_dir . $filename;

		$zip = new ZipArchive();
		if ( true !== $zip->open( $zip_path, ZipArchive::CREATE | ZipArchive::OVERWRITE ) ) {
			return new WP_Error( 'nbt_zip_failed', __( 'ZIPファイルの作成に失敗しました。', 'next-block-transporter' ) );
		}

		$manifest_media = array();
		$archived       = array();

		foreach ( $images as $index => $image ) {
			$source = $this->resolve_source_file( $image['url'], $image['attachment_id'] );

			if ( ! $source ) {
				// リモート画像やパス解決できないものはスキップしてログ的にmanifestへ記録。
				$manifest_media[] = array(
					'index'        => $index,
					'original_url' => $image['url'],
					'resolved'     => false,
				);
				continue;
			}

			// 同一添付ファイルが複数サイズで参照されていても、実体はZIPへ1回だけ格納して共有する。
			$dedupe_key = $image['attachment_id'] ? 'a' . $image['attachment_id'] : 'p' . $source['path'];
			if ( isset( $archived[ $dedupe_key ] ) ) {
				$archive_name = $archived[ $dedupe_key ];
			} else {
				$ext          = pathinfo( $source['path'], PATHINFO_EXTENSION );
				$archive_name = 'media/media-' . $index . '.' . $ext;
				$zip->addFile( $source['path'], $archive_name );
				$archived[ $dedupe_key ] = $archive_name;
			}

			$manifest_media[] = array(
				'index'             => $index,
				'original_url'      => $image['url'],
				'original_filename' => wp_basename( $source['path'] ),
				'archive_path'      => $archive_name,
				'attachment_id'     => $image['attachment_id'],
				'size_slug'         => $source['size_slug'],
				'resolved'          => true,
			);
		}

		$manifest = array(
			'format_version' => '1.0',
			'plugin'         => 'next-block-transporter',
			'plugin_version' => NBT_VERSION,
			'created_at'     => gmdate( 'c' ),
			'source_site'    => site_url(),
			'block_markup'   => $block_markup,
			'media'          => $manifest_media,
		);

		// JSON化に失敗した(不正なUTF-8を含む等)まま書き込むと manifest が空の壊れたパッケージを
		// 「成功」として返してしまうため、ここでエラーにする。
		$manifest_json = wp_json_encode( $manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
		if ( false === $manifest_json ) {
			$zip->close();
			wp_delete_file( $zip_path );
			return new WP_Error( 'nbt_manifest_encode_failed', __( 'パッケージ情報(manifest.json)の作成に失敗しました。', 'next-block-transporter' ) );
		}

		$zip->addFromString( 'manifest.json', $manifest_json );
		if ( ! $zip->close() ) {
			wp_delete_file( $zip_path );
			return new WP_Error( 'nbt_zip_failed', __( 'ZIPファイルの作成に失敗しました。', 'next-block-transporter' ) );
		}

		return array(
			'zip_path' => $zip_path,
			'zip_url'  => trailingslashit( $upload_dir['baseurl'] ) . NBT_FS::TMP_DIRNAME . '/' . $filename,
			'filename' => $filename,
		);
	}

	/**
	 * ブロックマークアップ内の画像を抽出する
	 *
	 * `parse_blocks()` でブロックツリーへ分解し、innerBlocks を再帰的にたどりながら
	 * 各ブロックの以下の箇所からメディア参照を収集する。
	 *   - HTML: `<img src="...">`(+ `wp-image-{id}` クラス)と `background-image:url(...)`
	 *   - ブロック属性(コメントJSON): cover / media-text 等の `url`+`id` / `mediaUrl`+`mediaId`
	 * これにより gallery(image の innerBlocks)・cover(背景画像)・media-text の
	 * 入れ子・background-image ケースを検出できる。同一URLは1エントリに重複排除する。
	 *
	 * @param string $block_markup 検出対象のシリアライズ済みブロックHTML。
	 * @return array<int, array{url:string, attachment_id:int|null}>
	 */
	private function extract_images_from_markup( $block_markup ) {
		$images = array();
		$seen   = array(); // url => $images 内のインデックス。重複排除・attachment_idの後追い補完に使う。

		$this->collect_images_from_blocks( parse_blocks( $block_markup ), $images, $seen );

		return $images;
	}

	/**
	 * ブロック配列を再帰的にたどってメディア参照を収集する
	 *
	 * @param array<int|string, array<string, mixed>>               $blocks parse_blocks() で得たブロック配列。
	 * @param array<int, array{url:string, attachment_id:int|null}> $images 収集結果(参照渡しで追記)。
	 * @param array<string, int>                                    $seen url => インデックス の重複排除マップ(参照渡し)。
	 * @return void
	 */
	private function collect_images_from_blocks( $blocks, &$images, &$seen ) {
		foreach ( $blocks as $block ) {
			// 1. コメントJSON属性(cover の url / media-text の mediaUrl など)から収集する。
			if ( ! empty( $block['blockName'] ) && ! empty( $block['attrs'] ) && is_array( $block['attrs'] ) ) {
				$this->collect_images_from_attrs( $block['blockName'], $block['attrs'], $images, $seen );
			}

			// 2. このブロック自身のHTML(innerBlocksの中身は含まない)から収集する。
			if ( ! empty( $block['innerHTML'] ) && is_string( $block['innerHTML'] ) ) {
				$this->collect_images_from_html( $block['innerHTML'], $images, $seen );
			}

			// 3. 入れ子ブロック(gallery→image 等)を再帰的にたどる。
			if ( ! empty( $block['innerBlocks'] ) && is_array( $block['innerBlocks'] ) ) {
				$this->collect_images_from_blocks( $block['innerBlocks'], $images, $seen );
			}
		}
	}

	/**
	 * ブロック属性からメディアURLを収集する
	 *
	 * `url` 属性はメディア本体を指すブロック(image/cover/video/audio/file)と、
	 * リンク先を指すブロック(button 等)で意味が異なるため、メディア本体を
	 * 持つコアブロックに限定して読み取り、誤検出を防ぐ。
	 *
	 * @param string                                                $block_name ブロック名(例: core/cover)。
	 * @param array<string, mixed>                                  $attrs ブロック属性。
	 * @param array<int, array{url:string, attachment_id:int|null}> $images 収集結果(参照渡し)。
	 * @param array<string, int>                                    $seen 重複排除マップ(参照渡し)。
	 * @return void
	 */
	private function collect_images_from_attrs( $block_name, $attrs, &$images, &$seen ) {
		// ブロック名 => [URL属性キー => ID属性キー]。
		$media_attr_map = array(
			'core/image'      => array( 'url' => 'id' ),
			'core/cover'      => array( 'url' => 'id' ),
			'core/media-text' => array( 'mediaUrl' => 'mediaId' ),
		);

		if ( ! isset( $media_attr_map[ $block_name ] ) ) {
			return;
		}

		foreach ( $media_attr_map[ $block_name ] as $url_key => $id_key ) {
			if ( empty( $attrs[ $url_key ] ) || ! is_string( $attrs[ $url_key ] ) ) {
				continue;
			}
			$attachment_id = ( isset( $attrs[ $id_key ] ) && is_numeric( $attrs[ $id_key ] ) ) ? (int) $attrs[ $id_key ] : null;
			$this->add_image( $attrs[ $url_key ], $attachment_id, $images, $seen );
		}
	}

	/**
	 * HTML断片から `<img>` と `background-image:url(...)` のメディアURLを収集する
	 *
	 * @param string                                                $html   走査対象のHTML。
	 * @param array<int, array{url:string, attachment_id:int|null}> $images 収集結果(参照渡し)。
	 * @param array<string, int>                                    $seen 重複排除マップ(参照渡し)。
	 * @return void
	 */
	private function collect_images_from_html( $html, &$images, &$seen ) {
		// <img src="..."> — wp-image-{id} クラスがあれば添付IDを優先採用する。
		if ( preg_match_all( '/<img[^>]+>/i', $html, $img_tags ) ) {
			foreach ( $img_tags[0] as $img_tag ) {
				if ( ! preg_match( '/src=["\']([^"\']+)["\']/i', $img_tag, $src_match ) ) {
					continue;
				}
				$attachment_id = null;
				if ( preg_match( '/wp-image-(\d+)/i', $img_tag, $id_match ) ) {
					$attachment_id = (int) $id_match[1];
				}
				$this->add_image( $src_match[1], $attachment_id, $images, $seen );
			}
		}

		// background-image:url(...) / background:...url(...)(cover 等の背景画像)。
		if ( preg_match_all( '/background(?:-image)?\s*:[^;"\']*url\(\s*["\']?([^"\')]+)["\']?\s*\)/i', $html, $bg_matches ) ) {
			foreach ( $bg_matches[1] as $bg_url ) {
				$this->add_image( $bg_url, null, $images, $seen );
			}
		}
	}

	/**
	 * 収集結果へメディアURLを追加する(URL単位で重複排除)
	 *
	 * 添付IDが未指定の場合はURLから解決を試みる。既出URLの場合は追加せず、
	 * 後から添付IDが判明したときだけ既存エントリを補完する。
	 *
	 * @param string                                                $url           メディアURL。
	 * @param int|null                                              $attachment_id 判明している添付ファイルID(なければnull)。
	 * @param array<int, array{url:string, attachment_id:int|null}> $images 収集結果(参照渡し)。
	 * @param array<string, int>                                    $seen url => インデックス の重複排除マップ(参照渡し)。
	 * @return void
	 */
	private function add_image( $url, $attachment_id, &$images, &$seen ) {
		$url = trim( (string) $url );
		if ( '' === $url ) {
			return;
		}

		if ( ! $attachment_id ) {
			$resolved      = attachment_url_to_postid( $url );
			$attachment_id = $resolved ? $resolved : null;
		}

		if ( isset( $seen[ $url ] ) ) {
			// 既出URL。背景画像→imgタグ等でIDが後から判明した場合のみ補完する。
			$index = $seen[ $url ];
			if ( $attachment_id && isset( $images[ $index ] ) && empty( $images[ $index ]['attachment_id'] ) ) {
				$images[ $index ]['attachment_id'] = $attachment_id;
			}
			return;
		}

		$seen[ $url ] = count( $images );
		$images[]     = array(
			'url'           => $url,
			'attachment_id' => $attachment_id,
		);
	}

	/**
	 * エクスポートするファイル実体と、URLが指す画像サイズを解決する
	 *
	 * サムネイル等の縮小版URLが参照されていても、添付ファイルのオリジナル画像を
	 * エクスポート対象とし、URLがどの登録サイズを指しているかを size_slug として返す。
	 * (インポート側で各サイズを再生成し、対応するサイズのURLへ差し替えるため)
	 *
	 * @param string   $url           マークアップ中で参照されているメディアURL。
	 * @param int|null $attachment_id 添付ファイルID(解決できていない場合はnull)。
	 * @return array{path:string, size_slug:string}|false 解決できない場合はfalse
	 */
	private function resolve_source_file( $url, $attachment_id ) {
		// マークアップ(=リクエスト送信者が自由に書ける入力)中のIDが添付ファイルを指す場合のみ採用する。
		$attachment = $attachment_id ? get_post( $attachment_id ) : null;

		if ( $attachment && 'attachment' === $attachment->post_type ) {
			// 非公開投稿に添付されたメディア等、閲覧権限の無い添付ファイルは持ち出させない。
			// (URLフォールバックで同じファイルを読まれないよう、ここで打ち切る)
			if ( ! current_user_can( 'read_post', $attachment->ID ) ) {
				return false;
			}

			$original_path = wp_get_original_image_path( $attachment->ID );
			if ( ! $original_path ) {
				// 画像以外のメディア(PDF等)向けフォールバック。
				$original_path = get_attached_file( $attachment->ID );
			}

			// 添付ファイルのパスもuploads配下に限定する(メタ値の改ざん等でuploads外を指す場合に備える)。
			$upload_dir    = wp_upload_dir();
			$original_path = $original_path ? NBT_FS::within_dir( $original_path, $upload_dir['basedir'] ) : false;

			if ( $original_path && is_file( $original_path ) ) {
				return array(
					'path'      => $original_path,
					'size_slug' => $this->detect_size_slug( $url, $attachment->ID ),
				);
			}
		}

		// 添付IDが不明・オリジナルが見つからない場合は、URLが指すファイルそのものを実体として使う。
		$local_path = $this->resolve_local_path( $url );
		if ( ! $local_path ) {
			return false;
		}

		// URLフォールバックで解決したファイルが添付ファイルの縮小版・スケール前オリジナル等だった場合、
		// attachment_url_to_postid() では添付IDが解決できず上の read_post 判定を素通りしてしまう。
		// ファイルの持ち主の添付ファイルを特定し、閲覧権限が無ければ持ち出させない。
		if ( ! $this->current_user_can_read_owning_attachments( $local_path ) ) {
			return false;
		}

		return array(
			'path'      => $local_path,
			'size_slug' => 'full',
		);
	}

	/**
	 * マークアップ中のURLが添付ファイルのどの登録サイズを指しているかを判定する
	 *
	 * @param string $url           マークアップ中で参照されているメディアURL。
	 * @param int    $attachment_id 添付ファイルID。
	 * @return string 一致した画像サイズのスラッグ(判定できない場合は full)
	 */
	private function detect_size_slug( $url, $attachment_id ) {
		$url_basename = wp_basename( (string) wp_parse_url( $url, PHP_URL_PATH ) );
		/**
		 * 添付メタデータはDB上の値で、他プラグイン等により想定外の形になっている可能性があるため緩い型で扱い、実行時に検証する。
		 *
		 * @var array<string, mixed>|false $meta
		 */
		$meta = wp_get_attachment_metadata( $attachment_id );

		if ( is_array( $meta ) && ! empty( $meta['sizes'] ) && is_array( $meta['sizes'] ) ) {
			foreach ( $meta['sizes'] as $slug => $size_info ) {
				if ( is_array( $size_info ) && isset( $size_info['file'] ) && $size_info['file'] === $url_basename ) {
					return (string) $slug;
				}
			}
		}

		return 'full';
	}

	/**
	 * アップロードURLをサーバー上の実ファイルパスに変換する
	 *
	 * メディアライブラリに登録されていないファイルのフォールバック経路のため、
	 * uploads配下にある他プラグインの非公開ファイル(ログ・バックアップ・保護された
	 * ダウンロード商品等)を持ち出されないよう、以下をすべて満たすものに限定する。
	 *   - 実パスがuploads配下に収まり、本プラグインの一時作業フォルダ外であること
	 *   - 実内容まで検証した画像ファイルで、サイトで許可されたMIMEタイプであること
	 *
	 * @param string $url 変換対象のメディアURL。
	 * @return string|false
	 */
	private function resolve_local_path( $url ) {
		$upload_dir = wp_upload_dir();

		if ( 0 !== strpos( $url, trailingslashit( $upload_dir['baseurl'] ) ) ) {
			return false;
		}

		// クエリ文字列・フラグメントは実ファイルパスに含めない。
		$relative  = (string) wp_parse_url( substr( $url, strlen( $upload_dir['baseurl'] ) ), PHP_URL_PATH );
		$candidate = $upload_dir['basedir'] . rawurldecode( $relative );

		// URLに `../` 等が含まれる細工でuploads外(wp-config.php等)を指すのを防ぐため、
		// 実パスがuploadsディレクトリ内に収まっていることを検証する。
		$safe_path = NBT_FS::within_dir( $candidate, $upload_dir['basedir'] );
		if ( ! $safe_path || ! is_file( $safe_path ) ) {
			return false;
		}

		// 一時作業フォルダ(他ユーザーのエクスポートZIP・インポート展開物)は対象外。
		if ( NBT_FS::within_dir( $safe_path, trailingslashit( $upload_dir['basedir'] ) . NBT_FS::TMP_DIRNAME ) ) {
			return false;
		}

		// 実内容を検証した画像のみ許可する(拡張子偽装やログ・アーカイブ等の持ち出しを防ぐ)。
		$check = wp_check_filetype_and_ext( $safe_path, wp_basename( $safe_path ) );
		if ( empty( $check['type'] ) || 0 !== strpos( $check['type'], 'image/' ) || ! wp_get_image_mime( $safe_path ) ) {
			return false;
		}
		if ( ! in_array( $check['type'], array_values( get_allowed_mime_types() ), true ) ) {
			return false;
		}

		return $safe_path;
	}

	/**
	 * Uploads配下のファイルを持つ添付ファイルすべてに、現在のユーザーの閲覧権限があるかを判定する
	 *
	 * 添付ファイルの縮小版(`photo-300x200.jpg`)・スケール前オリジナル(`photo.jpg` に対する
	 * `photo-scaled.jpg`)・画像編集前のバックアップ(`photo-e{timestamp}.jpg` に対する `photo.jpg`)は
	 * `_wp_attached_file` と一致しないため、attachment_url_to_postid() では持ち主を特定できない。
	 * そこでファイル名からサイズ・編集サフィックスを取り除いた共通の語幹で候補の添付ファイルを絞り込み、
	 * 各候補のメタデータに当該ファイルが含まれる場合に限り持ち主とみなして閲覧権限を確認する。
	 *
	 * @param string $path uploads配下に収まることを検証済みのファイルの絶対パス。
	 * @return bool どの添付ファイルにも属さない、または属する添付ファイルすべてを閲覧できる場合 true
	 */
	private function current_user_can_read_owning_attachments( $path ) {
		global $wpdb;

		$upload_dir = wp_upload_dir();
		$real_base  = realpath( $upload_dir['basedir'] );
		if ( ! $real_base ) {
			return false;
		}
		$base = trailingslashit( wp_normalize_path( $real_base ) );
		$path = wp_normalize_path( $path );
		if ( 0 !== strpos( $path, $base ) ) {
			return false;
		}

		$relative = substr( $path, strlen( $base ) );
		$basename = wp_basename( $relative );
		$dir      = dirname( $relative );
		$dir      = '.' === $dir ? '' : trailingslashit( $dir );

		// 縮小版の `-{幅}x{高さ}` と、画像編集で付く `-e{13桁}` を取り除いた語幹を求める。
		$stem = (string) pathinfo( $basename, PATHINFO_FILENAME );
		$stem = (string) preg_replace( '/-\d+x\d+$/', '', $stem );
		$stem = (string) preg_replace( '/-e\d{13}$/', '', $stem );
		if ( '' === $stem ) {
			return false;
		}

		// 語幹が同じ添付ファイル(`photo.jpg` / `photo-scaled.jpg` / `photo-e….jpg` 等)を候補として取得する。
		$prefix = $wpdb->esc_like( $dir . $stem );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- attachment_url_to_postid() と同様、添付ファイルのパスで持ち主を逆引きするため。
		$candidate_ids = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = '_wp_attached_file' AND ( meta_value LIKE %s OR meta_value LIKE %s )",
				$prefix . '.%',
				$prefix . '-%'
			)
		);

		foreach ( $candidate_ids as $candidate_id ) {
			$attachment_id = (int) $candidate_id;
			if ( ! in_array( $basename, $this->get_attachment_file_basenames( $attachment_id ), true ) ) {
				// 語幹が偶然一致しただけの無関係な添付ファイル(`photo-2.jpg` 等)は対象外。
				continue;
			}
			if ( ! current_user_can( 'read_post', $attachment_id ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * 添付ファイルに属する全ファイル(本体・オリジナル・各サイズ・編集前バックアップ)のファイル名を返す
	 *
	 * @param int $attachment_id 添付ファイルID。
	 * @return string[] ファイル名(ディレクトリを含まない)の一覧
	 */
	private function get_attachment_file_basenames( $attachment_id ) {
		$basenames = array();

		$attached_file = get_post_meta( $attachment_id, '_wp_attached_file', true );
		if ( is_string( $attached_file ) && '' !== $attached_file ) {
			$basenames[] = wp_basename( $attached_file );
		}

		/**
		 * 添付メタデータはDB上の値で、他プラグイン等により想定外の形になっている可能性があるため緩い型で扱い、実行時に検証する。
		 *
		 * @var array<string, mixed>|false $meta
		 */
		$meta = wp_get_attachment_metadata( $attachment_id );
		if ( is_array( $meta ) ) {
			foreach ( array( 'file', 'original_image' ) as $key ) {
				if ( ! empty( $meta[ $key ] ) && is_string( $meta[ $key ] ) ) {
					$basenames[] = wp_basename( $meta[ $key ] );
				}
			}
			if ( ! empty( $meta['sizes'] ) && is_array( $meta['sizes'] ) ) {
				foreach ( $meta['sizes'] as $size_info ) {
					if ( is_array( $size_info ) && ! empty( $size_info['file'] ) && is_string( $size_info['file'] ) ) {
						$basenames[] = wp_basename( $size_info['file'] );
					}
				}
			}
		}

		// 画像編集前のファイル(本体・各サイズ)は _wp_attachment_backup_sizes に残る。
		$backup_sizes = get_post_meta( $attachment_id, '_wp_attachment_backup_sizes', true );
		if ( is_array( $backup_sizes ) ) {
			foreach ( $backup_sizes as $backup ) {
				if ( is_array( $backup ) && ! empty( $backup['file'] ) && is_string( $backup['file'] ) ) {
					$basenames[] = wp_basename( $backup['file'] );
				}
			}
		}

		return array_values( array_unique( $basenames ) );
	}
}
