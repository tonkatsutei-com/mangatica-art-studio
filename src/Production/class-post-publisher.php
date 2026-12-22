<?php
/**
 * Art Studio の合成ページを標準投稿・公開用 Media へ連携する（A-5）。
 *
 * @package Mangatica\ArtStudio
 */

namespace Mangatica\ArtStudio\Production;

use Mangatica\Episode\EpisodeRepository;
use Mangatica\Production\ProductionState;
use Mangatica\Publishing\PostComposer;
use Mangatica\Storage\PrivateStorage;
use Mangatica\Work\WorkRepository;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * 合成済みのページ画像を公開用 Media に登録し、標準投稿を作成する（A-5 の投稿・メディア連携）。
 *
 * - 手動操作（Art Studio 画面の admin-post）からのみ呼ぶ（自動公開は行わない）。
 * - 既定は下書き。`publish` の指定と公開権限があるときだけ公開する。
 * - Core の投稿（`EpisodePublisher` / `episode.publish` 工程）とは独立し、Core の
 *   `episodes.post_id`・`production_status`・`_mangatica_episode_id` は変更しない。
 * - 既存データの出力の一形態として扱い、契約（ライセンス）の判定では止めない
 *   （契約終了後も自分の成果物は投稿できる。既存の投稿・画像は保持される）。
 * - 冪等: 同じエピソードの Art Studio 投稿が既にあれば再利用し、ページが変わったときだけ更新する。
 */
final class PostPublisher {

	/**
	 * 投稿状態（下書き）。
	 */
	public const STATUS_DRAFT = 'draft';

	/**
	 * 投稿状態（公開）。
	 */
	public const STATUS_PUBLISH = 'publish';

	/**
	 * Core の `_mangatica_episode_id` と分けるためのメタキー。
	 */
	public const META_EPISODE = '_mangatica_art_studio_episode_id';

	/**
	 * 作品 ID のメタキー。
	 */
	public const META_WORK = '_mangatica_art_studio_work_id';

	/**
	 * ページ画像の添付 ID 一覧（カンマ区切り）のメタキー。
	 */
	public const META_PAGES = '_mangatica_art_studio_pages';

	/**
	 * ページ番号のメタキー（添付ごと）。
	 */
	public const META_PAGE_NO = '_mangatica_art_studio_page_no';

	/**
	 * 保存済みの投稿情報（production_data.artstudio.publication）を返す。
	 *
	 * @param int $episodeId エピソード ID。
	 * @return array post_id / post_status / attachment_ids / page_asset_ids / cover_attachment_id / updated_at
	 */
	public static function publication( int $episodeId ): array {
		$art = RenderState::get( $episodeId );
		$pub = isset( $art['publication'] ) && is_array( $art['publication'] ) ? $art['publication'] : array();
		return array_merge(
			array(
				'post_id'             => 0,
				'post_status'         => '',
				'attachment_ids'      => array(),
				'page_asset_ids'      => array(),
				'cover_attachment_id' => 0,
				'updated_at'          => '',
			),
			$pub
		);
	}

	/**
	 * エピソードの合成済みページから標準投稿を作成する（既存があれば再利用・更新する）。
	 *
	 * @param int    $episodeId エピソード ID。
	 * @param string $status    draft / publish。
	 * @return array|\WP_Error mode / post_id / post_status / attachment_ids / thumbnail_id / page_count
	 */
	public static function publish( int $episodeId, string $status = self::STATUS_DRAFT ) {
		$episode = $episodeId > 0 ? EpisodeRepository::get( $episodeId ) : null;
		if ( ! $episode ) {
			return new \WP_Error( 'episode_not_found', 'エピソードが見つかりません。' );
		}
		$work = WorkRepository::get( (int) $episode['work_id'] );
		if ( ! $work ) {
			return new \WP_Error( 'work_not_found', '作品が見つかりません。' );
		}
		$status = in_array( $status, array( self::STATUS_DRAFT, self::STATUS_PUBLISH ), true ) ? $status : self::STATUS_DRAFT;

		$pages = PageExporter::pages( $episodeId );
		if ( empty( $pages ) ) {
			return new \WP_Error( 'no_pages', '投稿できるページ画像がありません。先に作画とページ合成を実行してください。' );
		}
		$assetIds = array();
		foreach ( $pages as $page ) {
			$assetIds[] = (int) $page['asset_id'];
		}

		$art         = RenderState::get( $episodeId );
		$publication = self::publication( $episodeId );
		$existing    = self::findPost( $episodeId, (int) $publication['post_id'] );

		// 1) 既存の投稿がある: ページが変わっていなければ再利用（下書き → 公開の昇格のみ）、変わっていれば更新。
		if ( $existing > 0 ) {
			$storedAssets = array_map( 'intval', is_array( $publication['page_asset_ids'] ) ? $publication['page_asset_ids'] : array() );
			if ( $storedAssets !== $assetIds ) {
				$updated = self::refresh( $episode, $work, $art, $pages, $existing, $status, $publication );
				if ( is_wp_error( $updated ) ) {
					return $updated;
				}
				$targetStatus  = $updated['post_status'];
				$attachmentIds = $updated['attachment_ids'];
				$thumbnailId   = $updated['thumbnail_id'];
				$coverId       = $updated['cover_attachment_id'];
				$mode          = 'updated';
			} else {
				$targetStatus  = self::promote( $existing, $status );
				$attachmentIds = self::attachmentIds( $existing );
				$thumbnailId   = (int) get_post_thumbnail_id( $existing );
				$coverId       = (int) ( $publication['cover_attachment_id'] ?? 0 );
				$mode          = 'reused';
			}
			self::remember( $episodeId, $existing, $targetStatus, $attachmentIds, $assetIds, $thumbnailId, $coverId );
			return array(
				'mode'           => $mode,
				'post_id'        => $existing,
				'post_status'    => $targetStatus,
				'attachment_ids' => $attachmentIds,
				'thumbnail_id'   => $thumbnailId,
				'page_count'     => count( $pages ),
			);
		}

		// 2) 新規作成: ページ画像 → 公開用 Media、表紙（あれば）をアイキャッチにする。
		$composed        = self::compose( $episode, $work, $art );
		$created         = array();
		$pageAttachments = array();
		foreach ( $pages as $page ) {
			$attachmentId = self::addPageAttachment( $episodeId, $page, $composed['title'], $created );
			if ( is_wp_error( $attachmentId ) ) {
				self::deleteAttachments( $created );
				return $attachmentId;
			}
			$pageAttachments[] = $attachmentId;
		}
		$coverId     = self::addCoverAttachment( $episodeId, $art, $composed['title'], $created );
		$thumbnailId = $coverId > 0 ? $coverId : (int) $pageAttachments[0];

		$content = self::content( $composed, $pageAttachments );
		$postId  = wp_insert_post(
			array(
				'post_type'    => 'post',
				'post_status'  => $status,
				'post_title'   => $composed['title'],
				'post_content' => $content,
				'post_excerpt' => $composed['summary'],
				'post_author'  => self::resolveAuthor( $episode ),
				'meta_input'   => array(
					self::META_WORK                      => (int) $work['id'],
					self::META_EPISODE                   => $episodeId,
					self::META_PAGES                     => implode( ',', $pageAttachments ),
					'_mangatica_art_studio_episode_uuid' => (string) $episode['uuid'],
					'_mangatica_art_studio_generated'    => 1,
					'_thumbnail_id'                      => $thumbnailId,
				),
			),
			true
		);
		if ( is_wp_error( $postId ) || ! $postId ) {
			self::deleteAttachments( $created );
			return new \WP_Error( 'post_failed', '投稿を作成できませんでした。' );
		}
		$postId        = (int) $postId;
		$attachmentIds = $pageAttachments;
		self::remember( $episodeId, $postId, $status, $attachmentIds, $assetIds, $thumbnailId, $coverId );
		return array(
			'mode'           => 'created',
			'post_id'        => $postId,
			'post_status'    => $status,
			'attachment_ids' => $attachmentIds,
			'thumbnail_id'   => $thumbnailId,
			'page_count'     => count( $pages ),
		);
	}

	/**
	 * ページが変わった既存の投稿を更新する（添付と本文を作り直す）。
	 *
	 * @param array  $episode     エピソード行。
	 * @param array  $work        作品行。
	 * @param array  $art         Art Studio の状態。
	 * @param array  $pages       PageExporter::pages() の結果。
	 * @param int    $postId      投稿 ID。
	 * @param string $status      要求する投稿状態（draft / publish）。
	 * @param array  $publication 保存済みの投稿情報。
	 * @return array|\WP_Error
	 */
	private static function refresh( array $episode, array $work, array $art, array $pages, int $postId, string $status, array $publication ) {
		$episodeId       = (int) $episode['id'];
		$composed        = self::compose( $episode, $work, $art );
		$created         = array();
		$pageAttachments = array();
		foreach ( $pages as $page ) {
			$attachmentId = self::addPageAttachment( $episodeId, $page, $composed['title'], $created );
			if ( is_wp_error( $attachmentId ) ) {
				self::deleteAttachments( $created );
				return $attachmentId;
			}
			$pageAttachments[] = $attachmentId;
		}
		// 表紙: 既存の表紙添付が生きていれば再利用し、無ければ作り直す。
		$coverId = (int) ( $publication['cover_attachment_id'] ?? 0 );
		if ( $coverId > 0 && ! get_post( $coverId ) ) {
			$coverId = 0;
		}
		if ( $coverId <= 0 ) {
			$coverId = self::addCoverAttachment( $episodeId, $art, $composed['title'], $created );
		}
		$thumbnailId = $coverId > 0 ? $coverId : (int) $pageAttachments[0];

		$current = (string) get_post_status( $postId );
		$target  = ( self::STATUS_PUBLISH === $status || 'publish' === $current ) ? 'publish' : $current;
		if ( '' === $target || 'auto-draft' === $target || 'inherit' === $target ) {
			$target = self::STATUS_DRAFT;
		}
		$updated = wp_update_post(
			array(
				'ID'           => $postId,
				'post_title'   => $composed['title'],
				'post_content' => self::content( $composed, $pageAttachments ),
				'post_excerpt' => $composed['summary'],
				'post_status'  => $target,
			),
			true
		);
		if ( is_wp_error( $updated ) ) {
			self::deleteAttachments( $created );
			return new \WP_Error( 'post_failed', '投稿を更新できませんでした。' );
		}

		$oldPages = self::attachmentIds( $postId );
		update_post_meta( $postId, self::META_PAGES, implode( ',', $pageAttachments ) );
		update_post_meta( $postId, '_thumbnail_id', $thumbnailId );
		foreach ( $oldPages as $oldId ) {
			if ( ! in_array( $oldId, $pageAttachments, true ) && $oldId !== $coverId ) {
				wp_delete_attachment( $oldId, true );
			}
		}
		return array(
			'post_id'             => $postId,
			'post_status'         => (string) get_post_status( $postId ),
			'attachment_ids'      => $pageAttachments,
			'thumbnail_id'        => $thumbnailId,
			'cover_attachment_id' => $coverId,
		);
	}

	/**
	 * ページ画像の添付を作成する。
	 *
	 * @param int    $episodeId エピソード ID。
	 * @param array  $page      PageExporter::pages() の 1 件。
	 * @param string $title     添付のタイトル（alt にも使う）。
	 * @param int[]  $created   作成済みの添付 ID（失敗時の削除用。参照渡し）。
	 * @return int|\WP_Error
	 */
	private static function addPageAttachment( int $episodeId, array $page, string $title, array &$created ) {
		$data = PageExporter::readPage( $episodeId, (int) $page['page_no'] );
		if ( is_wp_error( $data ) ) {
			return $data;
		}
		$attachmentId = self::insertAttachment(
			(string) $data['bytes'],
			(string) $data['mime'],
			(string) $page['file'],
			$title,
			$episodeId,
			array( self::META_PAGE_NO => (int) $page['page_no'] )
		);
		if ( is_wp_error( $attachmentId ) ) {
			return $attachmentId;
		}
		$created[] = $attachmentId;
		return $attachmentId;
	}

	/**
	 * 表紙の添付を作成する（表紙が無い・読めない場合は 0）。
	 *
	 * @param int    $episodeId エピソード ID。
	 * @param array  $art       Art Studio の状態。
	 * @param string $title     添付のタイトル。
	 * @param int[]  $created   作成済みの添付 ID（参照渡し）。
	 * @return int
	 */
	private static function addCoverAttachment( int $episodeId, array $art, string $title, array &$created ): int {
		$cover = isset( $art['cover'] ) && is_array( $art['cover'] ) ? $art['cover'] : array();
		$bytes = self::coverBytes( $cover );
		if ( null === $bytes ) {
			return 0;
		}
		$mime         = self::normalizeMime( (string) ( $cover['mime'] ?? '' ) );
		$filename     = 'mangatica-art-studio-cover-ep' . $episodeId . '.' . self::extension( $mime );
		$attachmentId = self::insertAttachment(
			$bytes,
			$mime,
			$filename,
			$title,
			$episodeId,
			array( '_mangatica_art_studio_cover' => 1 )
		);
		if ( is_wp_error( $attachmentId ) ) {
			return 0;
		}
		$created[] = $attachmentId;
		return (int) $attachmentId;
	}

	/**
	 * 画像バイト列を公開用 Media へ登録する。
	 *
	 * @param string $bytes     画像バイト列。
	 * @param string $mime      MIME タイプ。
	 * @param string $filename  ファイル名。
	 * @param string $title     タイトル（alt にも使う）。
	 * @param int    $episodeId エピソード ID。
	 * @param array  $meta      追加メタ。
	 * @return int|\WP_Error
	 */
	private static function insertAttachment( string $bytes, string $mime, string $filename, string $title, int $episodeId, array $meta = array() ) {
		if ( ! function_exists( 'wp_generate_attachment_metadata' ) ) {
			require_once ABSPATH . 'wp-admin/includes/image.php';
		}
		$upload = wp_upload_bits( $filename, null, $bytes );
		if ( ! empty( $upload['error'] ) ) {
			return new \WP_Error( 'upload_failed', '公開用画像をアップロードできませんでした。' );
		}
		$attachmentId = wp_insert_attachment(
			array(
				'post_mime_type' => $mime,
				'post_title'     => $title,
				'post_status'    => 'inherit',
			),
			$upload['file']
		);
		if ( is_wp_error( $attachmentId ) || ! $attachmentId ) {
			if ( ! empty( $upload['file'] ) && is_string( $upload['file'] ) ) {
				wp_delete_file( $upload['file'] );
			}
			return new \WP_Error( 'attachment_failed', '公開用画像を登録できませんでした。' );
		}
		$attachmentId   = (int) $attachmentId;
		$attachmentMeta = wp_generate_attachment_metadata( $attachmentId, $upload['file'] );
		wp_update_attachment_metadata( $attachmentId, is_array( $attachmentMeta ) ? $attachmentMeta : array() );
		update_post_meta( $attachmentId, '_wp_attachment_image_alt', $title );
		update_post_meta( $attachmentId, self::META_EPISODE, $episodeId );
		foreach ( $meta as $key => $value ) {
			update_post_meta( $attachmentId, $key, $value );
		}
		return $attachmentId;
	}

	/**
	 * 作成済みの添付を削除する（失敗時の後片付け）。
	 *
	 * @param int[] $ids 添付 ID。
	 * @return void
	 */
	private static function deleteAttachments( array $ids ): void {
		foreach ( $ids as $id ) {
			$id = (int) $id;
			if ( $id > 0 ) {
				wp_delete_attachment( $id, true );
			}
		}
	}

	/**
	 * 保存済みの投稿 ID（生きていれば）またはメタ照合で既存の投稿を探す。
	 *
	 * @param int $episodeId    エピソード ID。
	 * @param int $storedPostId 保存済みの投稿 ID。
	 * @return int 見つからなければ 0。
	 */
	private static function findPost( int $episodeId, int $storedPostId ): int {
		if ( $storedPostId > 0 ) {
			$post = get_post( $storedPostId );
			if ( $post && 'post' === (string) $post->post_type && 'trash' !== (string) $post->post_status ) {
				return (int) $post->ID;
			}
		}
		$found = get_posts(
			array(
				'post_type'   => 'post',
				'post_status' => 'any',
				'numberposts' => 1,
				'fields'      => 'ids',
				'meta_key'    => self::META_EPISODE, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
				'meta_value'  => (string) $episodeId, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
			)
		);
		return ! empty( $found ) ? (int) $found[0] : 0;
	}

	/**
	 * 投稿に紐付いたページ画像の添付 ID を返す。
	 *
	 * @param int $postId 投稿 ID。
	 * @return int[]
	 */
	private static function attachmentIds( int $postId ): array {
		$raw = get_post_meta( $postId, self::META_PAGES, true );
		if ( ! is_string( $raw ) || '' === $raw ) {
			return array();
		}
		return array_values( array_filter( array_map( 'intval', explode( ',', $raw ) ) ) );
	}

	/**
	 * 既存投稿を要求された公開状態へ進める（公開 → 下書きへの降格は行わない）。
	 *
	 * @param int    $postId 投稿 ID。
	 * @param string $status 要求する投稿状態（draft / publish）。
	 * @return string 実際の投稿状態。
	 */
	private static function promote( int $postId, string $status ): string {
		$current = (string) get_post_status( $postId );
		if ( self::STATUS_PUBLISH !== $status || 'publish' === $current ) {
			return $current;
		}
		$updated = wp_update_post(
			array(
				'ID'          => $postId,
				'post_status' => 'publish',
			),
			true
		);
		if ( is_wp_error( $updated ) ) {
			return $current;
		}
		return (string) get_post_status( $postId );
	}

	/**
	 * 投稿のタイトル・概要・セリフ・注意書きを組み立てる（未エスケープの生の値）。
	 *
	 * セリフは Art Studio の独立データ（lettering）を優先し、無ければ Core の脚本から作る。
	 *
	 * @param array $episode エピソード行。
	 * @param array $work    作品行。
	 * @param array $art     Art Studio の状態。
	 * @return array title / summary / dialogues / notice
	 */
	private static function compose( array $episode, array $work, array $art ): array {
		$base      = PostComposer::compose( $episode, $work );
		$dialogues = isset( $base['dialogues'] ) && is_array( $base['dialogues'] ) ? $base['dialogues'] : array();
		$panels    = isset( $art['lettering']['panels'] ) && is_array( $art['lettering']['panels'] ) ? $art['lettering']['panels'] : array();
		$lettering = array();
		foreach ( $panels as $panel ) {
			if ( ! is_array( $panel ) ) {
				continue;
			}
			$text = trim( (string) ( $panel['text'] ?? '' ) );
			if ( '' === $text ) {
				continue;
			}
			$no          = (int) ( $panel['panel_no'] ?? 0 );
			$lettering[] = array(
				'label' => sprintf( 'コマ%d', $no > 0 ? $no : count( $lettering ) + 1 ),
				'text'  => $text,
			);
		}
		if ( ! empty( $lettering ) ) {
			$dialogues = $lettering;
		}
		$workName  = trim( (string) ( $work['name'] ?? '' ) );
		$baseTitle = (string) ( $base['title'] ?? '' );
		$title     = $baseTitle;
		if ( '' !== $workName ) {
			if ( '' === $title ) {
				$title = $workName;
			} elseif ( false === strpos( $title, $workName ) ) {
				// 記事のタイトルに作品のタイトルを付ける（エピソードタイトルに既に含む場合は重複させない）。
				$title = $workName . ' - ' . $title;
			}
		}
		return array(
			'title'         => $title,
			'work_title'    => $workName,
			'episode_title' => $baseTitle,
			'summary'       => (string) ( $base['summary'] ?? '' ),
			'dialogues'     => $dialogues,
			'notice'        => (string) ( $base['notice'] ?? '' ),
		);
	}

	/**
	 * 投稿本文をテンプレートから描画する（エスケープはここで行う）。
	 *
	 * @param array $composed        compose() の結果。
	 * @param int[] $pageAttachments ページ画像の添付 ID（ページ番号順）。
	 * @return string
	 */
	private static function content( array $composed, array $pageAttachments ): string {
		$pages = array();
		$total = count( $pageAttachments );
		$index = 0;
		foreach ( $pageAttachments as $attachmentId ) {
			++$index;
			$url = wp_get_attachment_image_url( $attachmentId, 'large' );
			if ( ! $url ) {
				$url = wp_get_attachment_url( $attachmentId );
			}
			$pages[] = array(
				'no'      => $index,
				'url'     => esc_url( (string) $url ),
				'alt'     => esc_attr( $composed['title'] ),
				'label'   => $total > 1 ? esc_html( sprintf( /* translators: %d: page number */ __( '%d 頁', 'mangatica-art-studio' ), $index ) ) : '',
				'counter' => $total > 1 ? esc_html( sprintf( '%d / %d', $index, $total ) ) : '',
				'prev'    => ( $total > 1 && $index > 1 ) ? $index - 1 : 0,
				'next'    => ( $total > 1 && $index < $total ) ? $index + 1 : 0,
			);
		}
		$dialogues = array();
		foreach ( $composed['dialogues'] as $dialogue ) {
			if ( ! is_array( $dialogue ) ) {
				continue;
			}
			$dialogues[] = array(
				'label' => esc_html( (string) ( $dialogue['label'] ?? '' ) ),
				'text'  => esc_html( (string) ( $dialogue['text'] ?? '' ) ),
			);
		}
		$html = self::renderTemplate(
			'post-content',
			array(
				'work_title'    => esc_html( (string) ( $composed['work_title'] ?? '' ) ),
				'episode_title' => esc_html( (string) ( $composed['episode_title'] ?? '' ) ),
				'pages'         => $pages,
				'prev_label'    => esc_html__( '前へ', 'mangatica-art-studio' ),
				'next_label'    => esc_html__( '次へ', 'mangatica-art-studio' ),
				'summary'       => esc_html( $composed['summary'] ),
				'dialogues'     => $dialogues,
				'notice'        => esc_html( $composed['notice'] ),
			)
		);
		return wp_kses_post( $html );
	}

	/**
	 * テンプレートを描画して文字列を返す（HTML 分離。値は呼び出し側でエスケープ済み）。
	 *
	 * @param string $template テンプレート名（拡張子なし。英小文字・数字・ハイフン）。
	 * @param array  $model    テンプレート変数。
	 * @return string
	 */
	private static function renderTemplate( string $template, array $model = array() ): string {
		if ( ! preg_match( '/^[a-z0-9-]+$/', $template ) ) {
			return '';
		}
		$base = defined( 'MANGATICA_ART_STUDIO_PLUGIN_DIR' ) ? MANGATICA_ART_STUDIO_PLUGIN_DIR : dirname( __DIR__, 2 ) . '/';
		$file = $base . 'resources/templates/' . $template . '.php';
		if ( ! is_readable( $file ) ) {
			return '';
		}
		$render = static function ( string $__mangatica_template, array $__mangatica_model ): string {
			// phpcs:ignore WordPress.PHP.DontExtract.extract_extract -- テンプレートへ変数を渡すための限定使用。
			extract( $__mangatica_model, EXTR_SKIP );
			ob_start();
			include $__mangatica_template;
			return (string) ob_get_clean();
		};
		return $render( $file, $model );
	}

	/**
	 * 表紙画像のバイト列を非公開ストレージから読み出す（無い・読めない場合は null）。
	 *
	 * @param array $cover 表紙の状態。
	 * @return string|null
	 */
	private static function coverBytes( array $cover ): ?string {
		$key = (string) ( $cover['storage_key'] ?? '' );
		if ( '' === $key ) {
			return null;
		}
		$path = PrivateStorage::pathForKey( $key );
		if ( null === $path || ! is_readable( $path ) ) {
			return null;
		}
		$size = (int) @filesize( $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		if ( $size <= 0 || $size > PageExporter::MAX_PAGE_BYTES ) {
			return null;
		}
		$bytes = @file_get_contents( $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		return ( is_string( $bytes ) && '' !== $bytes ) ? $bytes : null;
	}

	/**
	 * MIME を対応形式（png / jpeg / webp）へ正規化する。
	 *
	 * @param string $mime 入力の MIME。
	 * @return string
	 */
	private static function normalizeMime( string $mime ): string {
		$mime = strtolower( trim( $mime ) );
		if ( in_array( $mime, array( 'image/png', 'image/jpeg', 'image/webp' ), true ) ) {
			return $mime;
		}
		return 'image/png';
	}

	/**
	 * MIME に対応する拡張子を返す。
	 *
	 * @param string $mime 正規化済み MIME。
	 * @return string
	 */
	private static function extension( string $mime ): string {
		switch ( $mime ) {
			case 'image/jpeg':
				return 'jpg';
			case 'image/webp':
				return 'webp';
			default:
				return 'png';
		}
	}

	/**
	 * 投稿の作成者を決める。
	 *
	 * @param array $episode エピソード行。
	 * @return int
	 */
	private static function resolveAuthor( array $episode ): int {
		$state     = ProductionState::get( $episode );
		$options   = isset( $state['options'] ) && is_array( $state['options'] ) ? $state['options'] : array();
		$requested = isset( $options['requested_by'] ) ? (int) $options['requested_by'] : 0;
		if ( $requested > 0 && user_can( $requested, 'edit_posts' ) ) {
			return $requested;
		}
		$admins = get_users(
			array(
				'role'   => 'administrator',
				'number' => 1,
				'fields' => 'ID',
			)
		);
		return ! empty( $admins ) ? (int) $admins[0] : 0;
	}

	/**
	 * 投稿情報を状態（production_data.artstudio.publication）へ保存する。
	 *
	 * @param int    $episodeId     エピソード ID。
	 * @param int    $postId        投稿 ID。
	 * @param string $status        投稿状態。
	 * @param int[]  $attachmentIds ページ画像の添付 ID。
	 * @param int[]  $assetIds      ページの素材 ID。
	 * @param int    $thumbnailId   アイキャッチの添付 ID。
	 * @param int    $coverId       表紙の添付 ID。
	 * @return void
	 */
	private static function remember( int $episodeId, int $postId, string $status, array $attachmentIds, array $assetIds, int $thumbnailId, int $coverId ): void {
		$attachmentIds = array_values( array_map( 'intval', $attachmentIds ) );
		$assetIds      = array_values( array_map( 'intval', $assetIds ) );
		RenderState::update(
			$episodeId,
			static function ( array $art ) use ( $postId, $status, $attachmentIds, $assetIds, $thumbnailId, $coverId ) {
				$art['publication'] = array(
					'post_id'             => $postId,
					'post_status'         => $status,
					'attachment_ids'      => $attachmentIds,
					'page_asset_ids'      => $assetIds,
					'thumbnail_id'        => $thumbnailId,
					'cover_attachment_id' => $coverId,
					'page_count'          => count( $assetIds ),
					'updated_at'          => gmdate( 'Y-m-d H:i:s' ),
				);
				return $art;
			}
		);
	}
}
