<?php
/**
 * Art Studio の制作状態（production_data.artstudio）の読み書き。
 *
 * @package Mangatica\ArtStudio
 */

namespace Mangatica\ArtStudio\Production;

use Mangatica\ArtStudio\Layout\LayoutOverrides;
use Mangatica\Core\Logger;
use Mangatica\Episode\EpisodeRepository;
use Mangatica\Production\ProductionState;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * `episodes.production_data.artstudio` を安全に読み書きする。
 *
 * 構造:
 * - used: Art Studio を使用したか（契約終了後も保持し、実行前フィルタの判定に使う）。
 * - mode: panel / page / hybrid。
 * - layout / layout_options / plan: 直近の作画計画（合成時に同じ配置を使う）。
 * - panels[no]: コマ画像（asset_id / storage_key / mime / width / height / bytes / generation 等）。
 * - pages[no]: ページ画像（asset_id / storage_key / base_asset_id / render_mode / panel_asset_ids 等）。
 * - pages_stale: コマ再生成などで再合成が必要なページ番号。
 * - lettering: 吹き出し・セリフ（パネル番号キー）の独立データ。
 * - overrides: 視覚的編集の上書き（`panels[page_no][panel_no]`＝ページ基準、`lettering[panel_no]`＝コマ基準）。
 * - last_render: 直近の作画ジョブ（自動合成の連鎖に使う）。
 * - publication: 標準投稿への連携情報（post_id / post_status / attachment_ids / page_asset_ids 等。A-5）。
 * - evaluation: AI 品質評価の結果（artstudio.evaluate。status / score / dimensions / issues / pages / page_assets 等）。
 */
final class RenderState {

	/**
	 * ルートキー。
	 */
	public const ROOT = 'artstudio';

	/**
	 * 既定値。
	 *
	 * @return array
	 */
	public static function defaults(): array {
		return array(
			'used'          => false,
			'mode'          => '',
			'layout'        => '',
			'layout_options' => array(),
			'plan'          => array(),
			'panels'        => array(),
			'pages'         => array(),
			'pages_stale'   => array(),
			'pending_panels' => array(),
			'lettering'     => array(),
			'overrides'     => array(
				'panels'    => array(),
				'lettering' => array(),
			),
			'cover'         => array(),
			'last_render'   => array(),
			'publication'   => array(),
			'evaluation'    => array(),
		);
	}

	/**
	 * エピソードの Art Studio 状態を取得する。
	 *
	 * @param int $episodeId エピソード ID。
	 * @return array
	 */
	public static function get( int $episodeId ): array {
		$episode = EpisodeRepository::get( $episodeId );
		if ( ! $episode ) {
			return self::defaults();
		}
		$state = ProductionState::get( $episode );
		$art   = isset( $state[ self::ROOT ] ) && is_array( $state[ self::ROOT ] ) ? $state[ self::ROOT ] : array();
		return self::normalize( $art );
	}

	/**
	 * 状態を変更して保存する（mutator は正規化済みの artstudio 配列を受け取り、返す）。
	 *
	 * @param int      $episodeId エピソード ID。
	 * @param callable $mutator   変更関数。
	 * @return array|\WP_Error 更新後の artstudio 配列。
	 */
	public static function update( int $episodeId, callable $mutator ) {
		$updated = ProductionState::update(
			$episodeId,
			static function ( array $state ) use ( $mutator ) {
				$art   = isset( $state[ self::ROOT ] ) && is_array( $state[ self::ROOT ] ) ? $state[ self::ROOT ] : array();
				$art   = self::normalize( $art );
				$next  = $mutator( $art );
				$state[ self::ROOT ] = is_array( $next ) ? self::normalize( $next ) : self::normalize( array() );
				return $state;
			}
		);
		if ( is_wp_error( $updated ) ) {
			return $updated;
		}
		return self::normalize( isset( $updated[ self::ROOT ] ) && is_array( $updated[ self::ROOT ] ) ? $updated[ self::ROOT ] : array() );
	}

	/**
	 * 使用済みの記録を残す（契約終了後の実行前チェックに使う）。
	 *
	 * @param int   $episodeId エピソード ID。
	 * @param array $extra     追加で記録する値（mode / layout / used_at 等）。
	 * @return array|\WP_Error
	 */
	public static function markUsed( int $episodeId, array $extra = array() ) {
		return self::update(
			$episodeId,
			static function ( array $art ) use ( $extra ) {
				$art['used'] = true;
				foreach ( $extra as $key => $value ) {
					if ( in_array( $key, array( 'mode', 'layout', 'used_at' ), true ) ) {
						$art[ $key ] = $value;
					}
				}
				return $art;
			}
		);
	}

	/**
	 * コマの情報を保存する（指定コマだけを更新し、他のコマは保持する）。
	 *
	 * @param int   $episodeId エピソード ID。
	 * @param int   $panelNo   コマ番号。
	 * @param array $data      保存する値。
	 * @return array|\WP_Error
	 */
	public static function setPanel( int $episodeId, int $panelNo, array $data ) {
		return self::update(
			$episodeId,
			static function ( array $art ) use ( $panelNo, $data ) {
				$key           = (string) $panelNo;
				$current       = isset( $art['panels'][ $key ] ) && is_array( $art['panels'][ $key ] ) ? $art['panels'][ $key ] : array();
				$art['panels'][ $key ] = array_merge( $current, $data, array( 'panel_no' => $panelNo ) );
				return $art;
			}
		);
	}

	/**
	 * ページの情報を保存する（指定ページだけを更新し、他のページは保持する）。
	 *
	 * @param int   $episodeId エピソード ID。
	 * @param int   $pageNo    ページ番号。
	 * @param array $data      保存する値。
	 * @return array|\WP_Error
	 */
	public static function setPage( int $episodeId, int $pageNo, array $data ) {
		return self::update(
			$episodeId,
			static function ( array $art ) use ( $pageNo, $data ) {
				$key         = (string) $pageNo;
				$current     = isset( $art['pages'][ $key ] ) && is_array( $art['pages'][ $key ] ) ? $art['pages'][ $key ] : array();
				$art['pages'][ $key ] = array_merge( $current, $data, array( 'page_no' => $pageNo ) );
				return $art;
			}
		);
	}

	/**
	 * 再合成が必要なページを追加する。
	 *
	 * @param int   $episodeId エピソード ID。
	 * @param int[] $pages     ページ番号。
	 * @return array|\WP_Error
	 */
	public static function addStalePages( int $episodeId, array $pages ) {
		$pages = array_values( array_unique( array_filter( array_map( 'intval', $pages ) ) ) );
		return self::update(
			$episodeId,
			static function ( array $art ) use ( $pages ) {
				$art['pages_stale'] = array_values( array_unique( array_merge( $art['pages_stale'], $pages ) ) );
				sort( $art['pages_stale'] );
				return $art;
			}
		);
	}

	/**
	 * 合成済みのページを再合成対象から外す。
	 *
	 * @param int   $episodeId エピソード ID。
	 * @param int[] $pages     ページ番号。
	 * @return array|\WP_Error
	 */
	public static function clearStalePages( int $episodeId, array $pages ) {
		$pages = array_map( 'intval', $pages );
		return self::update(
			$episodeId,
			static function ( array $art ) use ( $pages ) {
				$art['pages_stale'] = array_values( array_diff( $art['pages_stale'], $pages ) );
				return $art;
			}
		);
	}

	/**
	 * 再生成されたコマをページごとに記録する（ハイブリッド合成で上書きする対象）。
	 *
	 * @param int   $episodeId エピソード ID。
	 * @param int   $pageNo    ページ番号。
	 * @param int[] $panelNos  再生成したコマ番号。
	 * @return array|\WP_Error
	 */
	public static function addPendingPanels( int $episodeId, int $pageNo, array $panelNos ) {
		$panelNos = array_values( array_unique( array_filter( array_map( 'intval', $panelNos ) ) ) );
		return self::update(
			$episodeId,
			static function ( array $art ) use ( $pageNo, $panelNos ) {
				$key     = (string) $pageNo;
				$current = isset( $art['pending_panels'][ $key ] ) && is_array( $art['pending_panels'][ $key ] ) ? $art['pending_panels'][ $key ] : array();
				$art['pending_panels'][ $key ] = array_values( array_unique( array_merge( array_map( 'intval', $current ), $panelNos ) ) );
				sort( $art['pending_panels'][ $key ] );
				return $art;
			}
		);
	}

	/**
	 * 合成済みページの上書き対象コマを解除する。
	 *
	 * @param int   $episodeId エピソード ID。
	 * @param int[] $pages     ページ番号。
	 * @return array|\WP_Error
	 */
	public static function clearPendingPanels( int $episodeId, array $pages ) {
		$keys = array_map( 'strval', array_map( 'intval', $pages ) );
		return self::update(
			$episodeId,
			static function ( array $art ) use ( $keys ) {
				foreach ( $keys as $key ) {
					unset( $art['pending_panels'][ $key ] );
				}
				return $art;
			}
		);
	}

	/**
	 * 吹き出し・セリフの独立データを保存する。
	 *
	 * @param int   $episodeId エピソード ID。
	 * @param array $lettering Lettering::build() の結果。
	 * @return array|\WP_Error
	 */
	public static function setLettering( int $episodeId, array $lettering ) {
		return self::update(
			$episodeId,
			static function ( array $art ) use ( $lettering ) {
				$art['lettering'] = $lettering;
				return $art;
			}
		);
	}

	/**
	 * 視覚的編集の上書き（コマ位置・吹き出し位置）を保存する（EXT-A05）。
	 *
	 * 値は LayoutOverrides::normalize() で検証して保存する（不正な値は捨てる）。
	 *
	 * @param int   $episodeId エピソード ID。
	 * @param array $overrides 上書き（panels / lettering）。
	 * @return array|\WP_Error
	 */
	public static function setOverrides( int $episodeId, array $overrides ) {
		return self::update(
			$episodeId,
			static function ( array $art ) use ( $overrides ) {
				$art['overrides'] = LayoutOverrides::normalize( $overrides );
				return $art;
			}
		);
	}

	/**
	 * 表紙（カバー画像）を保存する（EXT-A02）。
	 *
	 * @param int   $episodeId エピソード ID。
	 * @param array $data      保存する値（asset_id / storage_key / mime / width / height 等）。
	 * @return array|\WP_Error
	 */
	public static function setCover( int $episodeId, array $data ) {
		return self::update(
			$episodeId,
			static function ( array $art ) use ( $data ) {
				$art['cover'] = $data;
				return $art;
			}
		);
	}

	/**
	 * AI 品質評価の結果を保存する（artstudio.evaluate・EXT-A05）。
	 *
	 * @param int   $episodeId  エピソード ID。
	 * @param array $evaluation 評価結果（status / score / dimensions / issues / pages / page_assets 等）。
	 * @return array|\WP_Error
	 */
	public static function setEvaluation( int $episodeId, array $evaluation ) {
		return self::update(
			$episodeId,
			static function ( array $art ) use ( $evaluation ) {
				$art['evaluation'] = $evaluation;
				return $art;
			}
		);
	}

	/**
	 * 作画計画（モード・レイアウト・配置）を保存する。
	 *
	 * @param int    $episodeId     エピソード ID。
	 * @param string $mode          panel / page / hybrid。
	 * @param array  $layoutOptions レイアウト指定。
	 * @param array  $plan          PageLayout::plan() の結果。
	 * @return array|\WP_Error
	 */
	public static function setLayout( int $episodeId, string $mode, array $layoutOptions, array $plan ) {
		return self::update(
			$episodeId,
			static function ( array $art ) use ( $mode, $layoutOptions, $plan ) {
				$art['mode']           = $mode;
				$art['layout']         = isset( $plan['layout'] ) ? (string) $plan['layout'] : '';
				$art['layout_options'] = $layoutOptions;
				$art['plan']           = $plan;
				return $art;
			}
		);
	}

	/**
	 * 直近の作画ジョブを記録する（自動合成の連鎖に使う）。
	 *
	 * @param int   $episodeId エピソード ID。
	 * @param array $data      job_id / task / panels / pages。
	 * @return array|\WP_Error
	 */
	public static function setLastRender( int $episodeId, array $data ) {
		return self::update(
			$episodeId,
			static function ( array $art ) use ( $data ) {
				$art['last_render'] = $data;
				return $art;
			}
		);
	}

	/**
	 * 工程を完了として記録する。
	 *
	 * @param int    $episodeId エピソード ID。
	 * @param string $step      工程 ID。
	 * @param array  $data      付加情報。
	 * @return void
	 */
	public static function completeStep( int $episodeId, string $step, array $data = array() ): void {
		$data['status']        = 'completed';
		$data['completed_at']  = gmdate( 'Y-m-d H:i:s' );
		$data['error_code']    = null;
		$data['error_message'] = null;
		ProductionState::setStep( $episodeId, $step, $data );
		Logger::info(
			'production',
			'step_completed',
			sprintf( '工程が完了しました: %s', $step ),
			array( 'step' => $step ),
			array( 'episode_id' => $episodeId )
		);
	}

	/**
	 * 工程の失敗を記録する。
	 *
	 * @param int    $episodeId エピソード ID。
	 * @param string $step      工程 ID。
	 * @param string $code      エラーコード。
	 * @param string $message   メッセージ。
	 * @param bool   $retryable 再試行可能か。
	 * @return void
	 */
	public static function failStep( int $episodeId, string $step, string $code, string $message, bool $retryable = false ): void {
		$status = 'failed';
		if ( in_array( $code, array( 'exception', 'result_error', 'unknown' ), true ) ) {
			$status = 'unknown';
		} elseif ( $retryable ) {
			$status = 'attempted_failed';
		}
		ProductionState::setStep(
			$episodeId,
			$step,
			array(
				'status'        => $status,
				'error_code'    => $code,
				'error_message' => $message,
				'failed_at'     => gmdate( 'Y-m-d H:i:s' ),
			)
		);
		Logger::warning(
			'production',
			'step_failed',
			$message,
			array(
				'step'       => $step,
				'error_code' => $code,
			),
			array( 'episode_id' => $episodeId )
		);
	}

	/**
	 * 状態配列の既定値補完・正規化。
	 *
	 * @param array $art 生の artstudio 配列。
	 * @return array
	 */
	private static function normalize( array $art ): array {
		$art = array_merge( self::defaults(), $art );
		foreach ( array( 'layout_options', 'plan', 'panels', 'pages', 'pending_panels', 'lettering', 'cover', 'last_render', 'publication', 'evaluation' ) as $key ) {
			if ( ! is_array( $art[ $key ] ) ) {
				$art[ $key ] = array();
			}
		}
		if ( ! is_array( $art['pages_stale'] ) ) {
			$art['pages_stale'] = array();
		}
		$art['pages_stale'] = array_values( array_unique( array_filter( array_map( 'intval', $art['pages_stale'] ) ) ) );
		sort( $art['pages_stale'] );
		$art['overrides']   = LayoutOverrides::normalize( isset( $art['overrides'] ) ? $art['overrides'] : array() );
		$art['used']        = ! empty( $art['used'] );
		$art['mode']        = isset( $art['mode'] ) && is_string( $art['mode'] ) ? $art['mode'] : '';
		$art['layout']      = isset( $art['layout'] ) && is_string( $art['layout'] ) ? $art['layout'] : '';
		return $art;
	}
}
