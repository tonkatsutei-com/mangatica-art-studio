<?php
/**
 * Art Studio の視覚的編集（コマの位置・大きさ・吹き出し位置の上書き）のサービス。
 *
 * @package Mangatica\ArtStudio
 */

namespace Mangatica\ArtStudio\Production;

use Mangatica\ArtStudio\Layout\LayoutOverrides;
use Mangatica\ArtStudio\Layout\PageLayout;
use Mangatica\ArtStudio\License\Capabilities;
use Mangatica\Episode\EpisodeRepository;
use Mangatica\Production\ProductionState;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * コマの位置・大きさと吹き出しの位置を上書きし、ページの再合成をキューへ登録する（EXT-A05 視覚的編集）。
 *
 * - 上書きは `production_data.artstudio.overrides` に保存する（コマ＝ページ基準・吹き出し＝コマ基準の正規化座標）。
 * - 計画（`plan`）は既定レイアウトのまま保持し、合成時に `LayoutOverrides::applyToPlan()` で重ねる。
 * - 保存・戻すは Art Studio の編集操作のため、契約（ライセンス）が無効なら `capability_denied` を返す。
 * - 読み出し（model）は契約判定を伴わない（編集画面の表示用）。
 */
final class VisualEditor {

	/**
	 * 編集画面に渡すモデルを組み立てる（読み取り専用）。
	 *
	 * @param int $episodeId エピソード ID。
	 * @return array|\WP_Error
	 */
	public static function model( int $episodeId ) {
		$episode = $episodeId > 0 ? EpisodeRepository::get( $episodeId ) : null;
		if ( ! $episode ) {
			return new \WP_Error( 'episode_not_found', 'エピソードが見つかりません。' );
		}
		$storyboard = EpisodeRepository::decodeField( $episode, 'storyboard' );
		$rawPanels  = isset( $storyboard['panels'] ) && is_array( $storyboard['panels'] ) ? $storyboard['panels'] : array();
		if ( empty( $rawPanels ) ) {
			return new \WP_Error( 'storyboard_missing', 'ネームがありません。先にネームを生成してください。' );
		}
		$state    = RenderState::get( $episodeId );
		$resolved = self::planFor( $episode, $state, count( $rawPanels ) );
		if ( is_wp_error( $resolved ) ) {
			return $resolved;
		}
		$plan          = $resolved['plan'];
		$layoutOptions = $resolved['layout_options'];
		$overrides     = isset( $state['overrides'] ) && is_array( $state['overrides'] ) ? LayoutOverrides::normalize( $state['overrides'] ) : array(
			'panels'    => array(),
			'lettering' => array(),
		);
		$effective     = LayoutOverrides::applyToPlan( $plan, $overrides );
		$lettering     = ! empty( $state['lettering'] ) && is_array( $state['lettering'] ) ? $state['lettering'] : Lettering::build( $rawPanels, ProductionState::options( $episode ) );
		$entries       = isset( $lettering['panels'] ) && is_array( $lettering['panels'] ) ? $lettering['panels'] : array();
		$direction     = isset( $lettering['direction'] ) ? (string) $lettering['direction'] : Lettering::DIRECTION_VERTICAL;
		$dimensions    = PageLayout::dimensions( (string) $plan['layout'], $layoutOptions );
		$width         = (int) $dimensions['width'];
		$height        = (int) $dimensions['height'];

		$pagesOut = array();
		foreach ( isset( $effective['pages'] ) && is_array( $effective['pages'] ) ? $effective['pages'] : array() as $page ) {
			$pageNo = (int) ( $page['page_no'] ?? 0 );
			if ( $pageNo <= 0 ) {
				continue;
			}
			$reading    = isset( $page['reading'] ) ? (string) $page['reading'] : (string) $plan['reading'];
			$pixelRects = ImageCanvas::pixelRects( $page, $width, $height );
			$panelsOut  = array();
			foreach ( isset( $page['panels'] ) && is_array( $page['panels'] ) ? $page['panels'] : array() as $panel ) {
				$no   = (int) ( $panel['no'] ?? 0 );
				$cell = isset( $panel['cell'] ) && is_array( $panel['cell'] ) ? $panel['cell'] : array();
				$cell = array(
					'x' => (float) ( $cell['x'] ?? 0 ),
					'y' => (float) ( $cell['y'] ?? 0 ),
					'w' => (float) ( $cell['w'] ?? 1 ),
					'h' => (float) ( $cell['h'] ?? 1 ),
				);
				$entry  = $entries[ (string) $no ] ?? $entries[ $no ] ?? null;
				$text   = is_array( $entry ) ? trim( (string) ( $entry['text'] ?? '' ) ) : '';
				$box    = $overrides['lettering'][ (string) $no ] ?? null;
				$bubble = array(
					'x' => 0.0,
					'y' => 0.0,
					'w' => 0.0,
					'h' => 0.0,
				);
				$itemDirection = is_array( $entry ) && isset( $entry['direction'] ) && in_array( (string) $entry['direction'], array( Lettering::DIRECTION_VERTICAL, Lettering::DIRECTION_HORIZONTAL ), true )
					? (string) $entry['direction']
					: $direction;
				$position = is_array( $entry ) && isset( $entry['bubble_position'] ) && is_array( $entry['bubble_position'] ) ? $entry['bubble_position'] : null;
				if ( isset( $pixelRects[ $no ] ) ) {
					$pixel  = Lettering::effectiveBubbleRect( $pixelRects[ $no ], $reading, is_array( $box ) ? $box : null, $text, $itemDirection, $position );
					$bubble = Lettering::pixelToBox( $pixelRects[ $no ], $pixel );
				}
				$panelsOut[]   = array(
					'no'                => $no,
					'overridden'        => ! empty( $panel['overridden'] ),
					'cell'              => $cell,
					'has_text'          => '' !== $text,
					'text'              => $text,
					'direction'         => $itemDirection,
					'bubble'            => $bubble,
					'bubble_overridden' => is_array( $box ),
				);
			}
			$pagesOut[] = array(
				'page_no'   => $pageNo,
				'width'     => $width,
				'height'    => $height,
				'has_image' => ! empty( $state['pages'][ $pageNo ]['asset_id'] ),
				'panels'    => $panelsOut,
			);
		}

		return array(
			'episode_id'  => $episodeId,
			'layout'      => (string) $plan['layout'],
			'reading'     => (string) $plan['reading'],
			'panel_total' => count( $rawPanels ),
			'pages'       => $pagesOut,
		);
	}

	/**
	 * コマの位置・大きさと吹き出しの位置を保存し、対象ページの再合成ジョブを登録する。
	 *
	 * 既存の上書きは保持し、指定されたページ・コマ・吹き出しだけを更新する。
	 *
	 * @param int   $episodeId エピソード ID。
	 * @param array $cells     `page_no => panel_no => {x,y,w,h}`（ページ基準）。
	 * @param array $bubbles   `panel_no => {x,y,w,h}`（コマ基準）。
	 * @return array|\WP_Error pages / job_id / overrides
	 */
	public static function save( int $episodeId, array $cells = array(), array $bubbles = array() ) {
		$guard = self::guard( $episodeId );
		if ( is_wp_error( $guard ) ) {
			return $guard;
		}
		$plan  = $guard['plan'];
		$state = $guard['state'];

		$validPages   = array();
		$validPanels  = array();
		$panelsByPage = array();
		foreach ( isset( $plan['pages'] ) && is_array( $plan['pages'] ) ? $plan['pages'] : array() as $page ) {
			$pageNo = (int) ( $page['page_no'] ?? 0 );
			if ( $pageNo <= 0 ) {
				continue;
			}
			$validPages[ $pageNo ]   = true;
			$panelsByPage[ $pageNo ] = array();
			foreach ( isset( $page['panels'] ) && is_array( $page['panels'] ) ? $page['panels'] : array() as $panel ) {
				$no = (int) ( $panel['no'] ?? 0 );
				if ( $no <= 0 ) {
					continue;
				}
				$validPanels[ $no ]        = true;
				$panelsByPage[ $pageNo ][] = $no;
			}
		}

		$cleanCells = array();
		foreach ( $cells as $pageKey => $pageCells ) {
			$pageNo = (int) $pageKey;
			if ( ! isset( $validPages[ $pageNo ] ) || ! is_array( $pageCells ) ) {
				return new \WP_Error( 'invalid_layout', 'ページ番号が不正です。' );
			}
			foreach ( $pageCells as $panelKey => $box ) {
				$panelNo = (int) $panelKey;
				if ( ! isset( $validPanels[ $panelNo ] ) || ! in_array( $panelNo, $panelsByPage[ $pageNo ], true ) ) {
					return new \WP_Error( 'invalid_layout', 'コマ番号が不正です。' );
				}
				$clean = LayoutOverrides::normalizeBox( $box );
				if ( is_wp_error( $clean ) ) {
					return $clean;
				}
				$cleanCells[ $pageNo ][ $panelNo ] = $clean;
			}
		}

		$cleanBubbles = array();
		foreach ( $bubbles as $panelKey => $box ) {
			$panelNo = (int) $panelKey;
			if ( ! isset( $validPanels[ $panelNo ] ) ) {
				return new \WP_Error( 'invalid_layout', 'コマ番号が不正です。' );
			}
			$clean = LayoutOverrides::normalizeBox( $box );
			if ( is_wp_error( $clean ) ) {
				return $clean;
			}
			$cleanBubbles[ $panelNo ] = $clean;
		}

		if ( empty( $cleanCells ) && empty( $cleanBubbles ) ) {
			return new \WP_Error( 'invalid_layout', '保存する編集内容がありません。' );
		}

		$merged = isset( $state['overrides'] ) && is_array( $state['overrides'] ) ? LayoutOverrides::normalize( $state['overrides'] ) : array(
			'panels'    => array(),
			'lettering' => array(),
		);
		$pages  = array();
		foreach ( $cleanCells as $pageNo => $list ) {
			foreach ( $list as $panelNo => $cell ) {
				$merged['panels'][ (string) $pageNo ][ (string) $panelNo ] = $cell;
				$pages[ $pageNo ] = $pageNo;
			}
		}
		foreach ( $cleanBubbles as $panelNo => $box ) {
			$merged['lettering'][ (string) $panelNo ] = $box;
			$pageNo = self::pageOfPanel( $panelsByPage, $panelNo );
			if ( $pageNo > 0 ) {
				$pages[ $pageNo ] = $pageNo;
			}
		}
		$pages = array_values( $pages );
		sort( $pages );

		RenderState::setOverrides( $episodeId, $merged );
		RenderState::addStalePages( $episodeId, $pages );
		$jobId = 0;
		$job   = Pipeline::enqueueCompose( $episodeId, array( 'pages' => $pages ) );
		if ( is_int( $job ) ) {
			$jobId = $job;
		}

		return array(
			'pages'     => $pages,
			'job_id'    => $jobId,
			'overrides' => $merged,
		);
	}

	/**
	 * 上書きを削除して既定のレイアウトへ戻し、対象ページの再合成ジョブを登録する。
	 *
	 * @param int $episodeId エピソード ID。
	 * @param int $pageNo    ページ番号（0 はすべてのページ）。
	 * @return array|\WP_Error pages / job_id / overrides
	 */
	public static function reset( int $episodeId, int $pageNo = 0 ) {
		$guard = self::guard( $episodeId );
		if ( is_wp_error( $guard ) ) {
			return $guard;
		}
		$plan   = $guard['plan'];
		$state  = $guard['state'];
		$all    = array();
		$byPage = array();
		foreach ( isset( $plan['pages'] ) && is_array( $plan['pages'] ) ? $plan['pages'] : array() as $page ) {
			$no = (int) ( $page['page_no'] ?? 0 );
			if ( $no <= 0 ) {
				continue;
			}
			$all[ $no ]    = $no;
			$byPage[ $no ] = array();
			foreach ( isset( $page['panels'] ) && is_array( $page['panels'] ) ? $page['panels'] : array() as $panel ) {
				$panelNo = (int) ( $panel['no'] ?? 0 );
				if ( $panelNo > 0 ) {
					$byPage[ $no ][] = $panelNo;
				}
			}
		}
		if ( $pageNo > 0 ) {
			if ( ! isset( $all[ $pageNo ] ) ) {
				return new \WP_Error( 'invalid_page_no', 'ページ番号が不正です。' );
			}
			$pages = array( $pageNo );
		} else {
			$pages = array_values( $all );
		}

		$merged = isset( $state['overrides'] ) && is_array( $state['overrides'] ) ? LayoutOverrides::normalize( $state['overrides'] ) : array(
			'panels'    => array(),
			'lettering' => array(),
		);
		foreach ( $pages as $no ) {
			unset( $merged['panels'][ (string) $no ] );
			foreach ( isset( $byPage[ $no ] ) ? $byPage[ $no ] : array() as $panelNo ) {
				unset( $merged['lettering'][ (string) $panelNo ] );
			}
		}

		RenderState::setOverrides( $episodeId, $merged );
		RenderState::addStalePages( $episodeId, $pages );
		$jobId = 0;
		$job   = Pipeline::enqueueCompose( $episodeId, array( 'pages' => $pages ) );
		if ( is_int( $job ) ) {
			$jobId = $job;
		}

		return array(
			'pages'     => $pages,
			'job_id'    => $jobId,
			'overrides' => $merged,
		);
	}

	/**
	 * 編集操作の前提確認（エピソード・ネーム・契約）。
	 *
	 * @param int $episodeId エピソード ID。
	 * @return array|\WP_Error episode / state / plan / layout_options
	 */
	private static function guard( int $episodeId ) {
		if ( ! Capabilities::isActive() ) {
			return new \WP_Error( 'capability_denied', 'Art Studio のライセンスが有効ではありません（期限切れまたは未認証）。' );
		}
		$episode = $episodeId > 0 ? EpisodeRepository::get( $episodeId ) : null;
		if ( ! $episode ) {
			return new \WP_Error( 'episode_not_found', 'エピソードが見つかりません。' );
		}
		$storyboard = EpisodeRepository::decodeField( $episode, 'storyboard' );
		$rawPanels  = isset( $storyboard['panels'] ) && is_array( $storyboard['panels'] ) ? $storyboard['panels'] : array();
		if ( empty( $rawPanels ) ) {
			return new \WP_Error( 'storyboard_missing', 'ネームがありません。先にネームを生成してください。' );
		}
		$state    = RenderState::get( $episodeId );
		$resolved = self::planFor( $episode, $state, count( $rawPanels ) );
		if ( is_wp_error( $resolved ) ) {
			return $resolved;
		}
		return array(
			'episode'        => $episode,
			'state'          => $state,
			'plan'           => $resolved['plan'],
			'layout_options' => $resolved['layout_options'],
		);
	}

	/**
	 * 合成（PageComposer）と同じ規則で計画とレイアウト指定を求める。
	 *
	 * @param array $episode    エピソード行。
	 * @param array $state      Art Studio 状態。
	 * @param int   $panelCount コマ数。
	 * @return array|\WP_Error plan / layout_options
	 */
	private static function planFor( array $episode, array $state, int $panelCount ) {
		$source        = ProductionState::options( $episode );
		$inputLayout   = RenderOptions::layoutOptions( $source );
		$layoutOptions = ! empty( $state['layout_options'] ) ? $state['layout_options'] : $inputLayout;
		if ( ! empty( $inputLayout ) && ! empty( $state['layout_options'] ) ) {
			$layoutOptions = array_merge( $state['layout_options'], $inputLayout );
		}
		if ( empty( $inputLayout ) && ! empty( $state['plan'] ) && is_array( $state['plan'] ) && (int) ( $state['plan']['panel_total'] ?? 0 ) === $panelCount ) {
			$plan = $state['plan'];
		} else {
			$plan = PageLayout::plan( $panelCount, $layoutOptions );
		}
		if ( is_wp_error( $plan ) ) {
			return $plan;
		}
		return array(
			'plan'           => $plan,
			'layout_options' => $layoutOptions,
		);
	}

	/**
	 * コマ番号から所属ページを求める。
	 *
	 * @param array $panelsByPage ページ番号 => コマ番号の配列。
	 * @param int   $panelNo      コマ番号。
	 * @return int ページ番号（見つからなければ 0）。
	 */
	private static function pageOfPanel( array $panelsByPage, int $panelNo ): int {
		foreach ( $panelsByPage as $pageNo => $list ) {
			if ( in_array( $panelNo, $list, true ) ) {
				return (int) $pageNo;
			}
		}
		return 0;
	}
}
