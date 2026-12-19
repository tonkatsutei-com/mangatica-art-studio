<?php
/**
 * Art Studio の画像生成（契約・予算・Core Gateway の共通化）。
 *
 * @package Mangatica\ArtStudio
 */

namespace Mangatica\ArtStudio\Production;

use Mangatica\AI\Abilities;
use Mangatica\AI\Gateway;
use Mangatica\ArtStudio\License\Capabilities;
use Mangatica\Budget\Budget;
use Mangatica\Core\Settings;
use Mangatica\Storage\FileReader;
use Mangatica\Task\Task;
use Mangatica\Task\TaskRegistry;
use Mangatica\Task\TaskResult;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * 作画 1 枚分の画像生成を実行する。
 *
 * - 契約（Capabilities）・制作停止・予算（予約→精算）を Core と同じ順序で確認する。
 * - 既定は Core の Gateway（WordPress AI Client）で画像を生成し、`image_writer` で保存する。
 * - フィルタ `mangatica_art_studio_generate_image` が画像バイト列（`bytes`）を返した場合は、
 *   外部 AI を呼ばずにその画像を保存する（自作バックエンドや検証用の差し替え口。AI の利用がないため課金なし）。
 */
final class ImageGateway {

	/**
	 * 画像生成を差し替えるフィルタ名。
	 */
	public const FILTER_GENERATE = 'mangatica_art_studio_generate_image';

	/**
	 * 画像を 1 枚生成し、writer で保存する。
	 *
	 * @param string   $taskId         タスク ID（価格表・状態記録用）。
	 * @param string   $prompt         作画プロンプト。
	 * @param array    $gatewayOptions aspect_ratio / dimensions / files 等。
	 * @param array    $job            ジョブ行。
	 * @param callable $writer         保存処理。`array $read` を受け取り、保存結果配列か WP_Error を返す。
	 * @return TaskResult
	 */
	public static function generate( string $taskId, string $prompt, array $gatewayOptions, array $job, callable $writer ): TaskResult {
		if ( Settings::isProductionPaused() ) {
			return TaskResult::failure( $taskId, 'production_paused', '制作は停止中です。', array( 'retryable' => false ) );
		}
		if ( ! Capabilities::isActive() ) {
			return TaskResult::failure( $taskId, 'capability_denied', 'Art Studio のライセンスが有効ではありません（期限切れまたは未認証）。', array( 'retryable' => false ) );
		}
		if ( '' === trim( $prompt ) ) {
			return TaskResult::failure( $taskId, 'prompt_missing', '作画プロンプトがありません。', array( 'retryable' => false ) );
		}

		$estimate = Budget::estimate( $taskId );
		if ( ! Budget::canSpend( $estimate ) ) {
			return TaskResult::failure( $taskId, 'budget_exceeded', '予算の上限を超えるため実行できません。', array( 'retryable' => false ) );
		}

		$override = apply_filters( self::FILTER_GENERATE, null, $prompt, $gatewayOptions, $taskId );

		$reserved = Budget::reserve(
			array(
				'task_type'  => $taskId,
				'work_id'    => isset( $job['work_id'] ) ? (int) $job['work_id'] : 0,
				'episode_id' => isset( $job['episode_id'] ) ? (int) $job['episode_id'] : 0,
				'job_id'     => isset( $job['id'] ) ? (int) $job['id'] : 0,
				'estimate'   => $estimate,
			)
		);
		if ( is_wp_error( $reserved ) ) {
			return TaskResult::failure( $taskId, $reserved->get_error_code(), $reserved->get_error_message(), array( 'retryable' => false ) );
		}
		$reservationId = (int) $reserved['id'];

		if ( is_wp_error( $override ) ) {
			Budget::release( $reservationId, (string) $override->get_error_code() );
			return TaskResult::failure( $taskId, (string) $override->get_error_code(), (string) $override->get_error_message(), array( 'retryable' => false ) );
		}
		if ( null !== $override ) {
			return self::generateViaOverride( $taskId, $override, $reservationId, $estimate, $writer );
		}

		if ( ! Abilities::isAiAvailable() ) {
			Budget::release( $reservationId, 'ai_unavailable' );
			return TaskResult::failure( $taskId, 'ai_unavailable', 'AI Client が利用できません。Connectors を設定してください。', array( 'retryable' => false ) );
		}

		$task = TaskRegistry::get( $taskId );
		if ( null === $task ) {
			$task = new Task( $taskId, 1, 'image.generate', null, '{{artwork_prompt}}', 1 );
		}
		$options               = $gatewayOptions;
		$options['attempts']   = isset( $job['attempts'] ) ? (int) $job['attempts'] : 0;
		$options['usage_refs'] = array(
			'work_id'        => isset( $job['work_id'] ) ? (int) $job['work_id'] : 0,
			'episode_id'     => isset( $job['episode_id'] ) ? (int) $job['episode_id'] : 0,
			'job_id'         => isset( $job['id'] ) ? (int) $job['id'] : 0,
			'reservation_id' => $reservationId,
			'estimated_cost' => $estimate,
		);
		$options['image_writer'] = static function ( $file ) use ( $writer ) {
			$read = FileReader::read( $file );
			if ( is_wp_error( $read ) ) {
				return $read;
			}
			return $writer( $read );
		};

		try {
			$result = ( new Gateway() )->run( $task, array( 'artwork_prompt' => $prompt ), $options );
		} catch ( \Throwable $e ) {
			$result = TaskResult::failure( $taskId, 'exception', $e->getMessage() );
		}
		Budget::settleByResult( $reservationId, $result, $estimate );
		return $result;
	}

	/**
	 * 差し替えフィルタが返した画像バイト列を検証して保存する（外部 AI を呼ばない）。
	 *
	 * @param string   $taskId        タスク ID。
	 * @param mixed    $override      フィルタの戻り値。
	 * @param int      $reservationId 予約行 ID。
	 * @param float    $estimate      概算費用。
	 * @param callable $writer        保存処理。
	 * @return TaskResult
	 */
	private static function generateViaOverride( string $taskId, $override, int $reservationId, float $estimate, callable $writer ): TaskResult {
		if ( ! is_array( $override ) || ! isset( $override['bytes'] ) || ! is_string( $override['bytes'] ) ) {
			Budget::release( $reservationId, 'invalid_override' );
			return TaskResult::failure( $taskId, 'invalid_override', '差し替え画像の形式が不正です。', array( 'retryable' => false ) );
		}
		$read = self::readBytes( $override['bytes'] );
		if ( is_wp_error( $read ) ) {
			Budget::release( $reservationId, (string) $read->get_error_code() );
			return TaskResult::failure( $taskId, (string) $read->get_error_code(), (string) $read->get_error_message(), array( 'retryable' => false ) );
		}
		try {
			$saved = $writer( $read );
		} catch ( \Throwable $e ) {
			$saved = new \WP_Error( 'asset_save_failed', $e->getMessage() );
		}
		if ( is_wp_error( $saved ) ) {
			Budget::release( $reservationId, (string) $saved->get_error_code() );
			return TaskResult::failure( $taskId, (string) $saved->get_error_code(), (string) $saved->get_error_message(), array( 'retryable' => false ) );
		}
		$result = TaskResult::success( $taskId, is_array( $saved ) ? $saved : array( 'image' => $saved ), array(), array( 'model' => 'override' ) );
		Budget::settleByResult( $reservationId, $result, $estimate );
		return $result;
	}

	/**
	 * 画像バイト列を検証する（Core FileReader と同じ基準: MIME・容量・寸法）。
	 *
	 * @param string $bytes 画像バイト列。
	 * @return array|\WP_Error bytes / mime / ext / width / height / size。
	 */
	private static function readBytes( string $bytes ) {
		$size = strlen( $bytes );
		if ( $size <= 0 ) {
			return new \WP_Error( 'empty_image', '画像データが空です。' );
		}
		$max = Settings::getInt( 'max_image_bytes' );
		if ( $max <= 0 ) {
			$max = 8 * 1024 * 1024;
		}
		if ( $size > $max ) {
			return new \WP_Error( 'image_too_large', '画像の容量が上限を超えています。' );
		}
		$info = @getimagesizefromstring( $bytes ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- 不正な画像は false で判定する。
		if ( ! is_array( $info ) || empty( $info[0] ) || empty( $info[1] ) || empty( $info['mime'] ) ) {
			return new \WP_Error( 'invalid_image', '画像として読み込めません。' );
		}
		$allowed = array(
			'image/jpeg' => 'jpg',
			'image/png'  => 'png',
			'image/webp' => 'webp',
		);
		$mime = (string) $info['mime'];
		if ( ! isset( $allowed[ $mime ] ) ) {
			return new \WP_Error( 'unsupported_image', '対応していない画像形式です。' );
		}
		if ( (int) $info[0] > 8192 || (int) $info[1] > 8192 ) {
			return new \WP_Error( 'image_dimensions_too_large', '画像の寸法が大きすぎます。' );
		}
		return array(
			'bytes'  => $bytes,
			'mime'   => $mime,
			'ext'    => $allowed[ $mime ],
			'width'  => (int) $info[0],
			'height' => (int) $info[1],
			'size'   => $size,
		);
	}
}
