<?php
/**
 * 作画画像への吹き出し・セリフ合成エンジン（Mangatica 共通・基本レタリング）。
 *
 * @package Mangatica\Shared
 */

namespace Mangatica\Shared\Lettering;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * AI が描いたコマ割り画像へ、ネームのセリフを縦書きの吹き出しとして合成する（基本レタリング）。
 *
 * - 画像内の文字は AI に描かせず、吹き出しとセリフを後から描く。
 * - コマ割りは 1 列 × コマ数 行の縦並び（上から下へ読む順）を前提に、コマ番号から画素矩形を求める。
 * - 吹き出しの位置はネームの `bubble_x` / `bubble_y`（コマ内の正規化座標・吹き出しの中心）を使う。
 *   未指定はコマの右上（右開きの既定）。
 * - しっぽは `tail_x` / `tail_y`（コマ内の正規化座標）があれば、吹き出しの縁からその点へ描く。
 *   吹き出しが話者（`tail_x` / `tail_y` の位置）に被る場合は、コマ内で話者から離れる方向へ自動で移動する。
 * - 吹き出しの形は文字量に応じて変える（短いセリフは楕円、長いセリフは角丸の長方形、短い叫びはギザギザ）。
 * - 縦書きでは省略記号を「…」に統一する（「...」「・・・」→「…」）。
 */
final class Engine {

	public const STATUS_APPLIED      = 'applied';
	public const STATUS_NO_TEXT      = 'no_text';
	public const STATUS_FONT_MISSING = 'font_missing';
	public const STATUS_FAILED       = 'failed';

	/**
	 * 吹き出しの既定位置（コマ内の正規化座標・右開きの右上）。
	 */
	private const DEFAULT_POSITION = array(
		'x' => 0.72,
		'y' => 0.22,
	);

	/**
	 * 吹き出しの内側（文字を置く楕円の内側）の比率（各辺 18% の余白）。
	 */
	private const INNER_RATIO = 0.64;

	/**
	 * コマ番号ごとの画素矩形（読み順）を返す。
	 *
	 * 1 コマ（1panel）は画像全体。複数コマは 1 列 × コマ数 行の縦並び（新聞 4 コマと同じ）とし、
	 * 上から下へ読む順にコマ番号 1, 2, 3, ... を割り当てる。
	 *
	 * @param int    $width      画像の幅（px）。
	 * @param int    $height     画像の高さ（px）。
	 * @param int    $panelCount コマ数（1〜8）。
	 * @param string $format     形式（4koma / 1panel）。
	 * @return array<int,array{x:float,y:float,w:float,h:float}>
	 */
	public static function panelRects( int $width, int $height, int $panelCount, string $format ): array {
		$width      = max( 1, $width );
		$height     = max( 1, $height );
		$panelCount = max( 1, min( 8, $panelCount ) );
		if ( 1 === $panelCount || '1panel' === $format ) {
			return array(
				array(
					'x' => 0.0,
					'y' => 0.0,
					'w' => (float) $width,
					'h' => (float) $height,
				),
			);
		}
		$cellH = $height / $panelCount;
		$rects = array();
		for ( $i = 0; $i < $panelCount; $i++ ) {
			$rects[] = array(
				'x' => 0.0,
				'y' => $i * $cellH,
				'w' => (float) $width,
				'h' => $cellH,
			);
		}
		return $rects;
	}

	/**
	 * 画像へ吹き出しとセリフを合成する。
	 *
	 * @param resource|\GdImage $image      GD の画像。
	 * @param array             $panels     ネームのコマ（dialogue / bubble_x / bubble_y / tail_x / tail_y）。
	 * @param int               $width      画像の幅（px）。
	 * @param int               $height     画像の高さ（px）。
	 * @param int               $panelCount コマ数。
	 * @param string            $format     形式（4koma / 1panel）。
	 * @param array             $options    オプション:
	 *                                       - font（string・使用するフォントの絶対パス）
	 *                                       - extract_brackets（bool・「」の中身だけにするか。既定 true）
	 *                                       - max_length（int・セリフの最大文字数。既定 120）
	 * @return array{status:string,bubbles:int}
	 */
	public static function apply( $image, array $panels, int $width, int $height, int $panelCount, string $format, array $options = array() ): array {
		if ( ! is_object( $image ) && ! is_resource( $image ) ) {
			return array( 'status' => self::STATUS_FAILED, 'bubbles' => 0 );
		}
		$extract    = ! isset( $options['extract_brackets'] ) || (bool) $options['extract_brackets'];
		$maxLength  = isset( $options['max_length'] ) ? max( 1, (int) $options['max_length'] ) : 120;
		$rects      = self::panelRects( $width, $height, $panelCount, $format );
		$target     = array();
		$index      = 0;
		foreach ( array_values( $panels ) as $panel ) {
			if ( ! is_array( $panel ) ) {
				++$index;
				continue;
			}
			$text = isset( $panel['dialogue'] ) ? Text::dialogue( (string) $panel['dialogue'], $extract, $maxLength ) : '';
			if ( '' !== $text && isset( $rects[ $index ] ) ) {
				$target[] = array(
					'rect'  => $rects[ $index ],
					'panel' => $panel,
					'text'  => $text,
				);
			}
			++$index;
		}
		if ( empty( $target ) ) {
			return array( 'status' => self::STATUS_NO_TEXT, 'bubbles' => 0 );
		}
		$font = isset( $options['font'] ) ? Font::valid( (string) $options['font'] ) : '';
		if ( '' === $font || ! function_exists( 'imagettftext' ) ) {
			return array( 'status' => self::STATUS_FONT_MISSING, 'bubbles' => 0 );
		}
		$white = imagecolorallocate( $image, 255, 255, 255 );
		$black = imagecolorallocate( $image, 0, 0, 0 );
		if ( false === $white || false === $black ) {
			return array( 'status' => self::STATUS_FAILED, 'bubbles' => 0 );
		}
		$drawn = 0;
		foreach ( $target as $item ) {
			if ( self::drawBubble( $image, $item['rect'], $item['panel'], $item['text'], $font, $white, $black ) ) {
				++$drawn;
			}
		}
		return array(
			'status'  => $drawn > 0 ? self::STATUS_APPLIED : self::STATUS_FAILED,
			'bubbles' => $drawn,
		);
	}

	/**
	 * 吹き出しの位置指定（コマ内の正規化座標・吹き出しの中心）を返す（未指定は既定の右上）。
	 *
	 * @param array $panel ネームのコマ。
	 * @return array{x:float,y:float}
	 */
	private static function bubblePosition( array $panel ): array {
		if ( ! isset( $panel['bubble_x'], $panel['bubble_y'] ) || ! is_numeric( $panel['bubble_x'] ) || ! is_numeric( $panel['bubble_y'] ) ) {
			return self::DEFAULT_POSITION;
		}
		return array(
			'x' => max( 0.0, min( 1.0, (float) $panel['bubble_x'] ) ),
			'y' => max( 0.0, min( 1.0, (float) $panel['bubble_y'] ) ),
		);
	}

	/**
	 * しっぽの先（コマ内の正規化座標）を返す（未指定・不正なら null）。
	 *
	 * @param array $panel ネームのコマ。
	 * @return array{x:float,y:float}|null
	 */
	private static function tailPosition( array $panel ): ?array {
		if ( ! isset( $panel['tail_x'], $panel['tail_y'] ) || ! is_numeric( $panel['tail_x'] ) || ! is_numeric( $panel['tail_y'] ) ) {
			return null;
		}
		return array(
			'x' => max( 0.0, min( 1.0, (float) $panel['tail_x'] ) ),
			'y' => max( 0.0, min( 1.0, (float) $panel['tail_y'] ) ),
		);
	}

	/**
	 * 1 つのコマへ吹き出し・しっぽ・文字を描く。
	 *
	 * @param resource|\GdImage $image GD の画像。
	 * @param array             $rect  コマの画素矩形。
	 * @param array             $panel ネームのコマ。
	 * @param string            $text  セリフ。
	 * @param string            $font  フォントの絶対パス。
	 * @param int               $white 白の色番号。
	 * @param int               $black 黒の色番号。
	 * @return bool 描けたら true。
	 */
	private static function drawBubble( $image, array $rect, array $panel, string $text, string $font, int $white, int $black ): bool {
		$chars = mb_str_split( $text, 1, 'UTF-8' );
		if ( empty( $chars ) ) {
			return false;
		}
		$shortSide = min( (float) $rect['w'], (float) $rect['h'] );
		$pad       = max( 4.0, $shortSide * 0.05 );
		// 長いセリフは縦長の吹き出しを許す（列数を抑えて縦書きに見せる）。
		$maxW      = min( (float) $rect['w'] - ( 2 * $pad ), (float) $rect['w'] * 0.50 );
		$maxH      = min( (float) $rect['h'] - ( 2 * $pad ), (float) $rect['h'] * 0.68 );
		if ( $maxW < 32.0 || $maxH < 24.0 ) {
			return false;
		}
		$shape = Shapes::choose( $text );
		// 文字サイズは控えめに（コマの短辺の約 4.7%・最大 28px）。収まらなければ縮小する。
		$start = (int) max( 10, min( 28, (int) round( $shortSide * 0.047 ) ) );
		$plan  = null;
		for ( $s = $start; $s >= 9; $s-- ) {
			$plan = self::planVertical( $chars, $s, $maxW, $maxH, $shape );
			if ( null !== $plan ) {
				break;
			}
			$plan = null;
		}
		if ( null === $plan ) {
			// 最小サイズでも収まらない場合は末尾を省略して収める。
			$plan = self::planTruncated( $chars, 9, $maxW, $maxH, $shape );
		}
		if ( null === $plan ) {
			return false;
		}

		$position = self::bubblePosition( $panel );
		$halfW    = $plan['bw'] / 2;
		$halfH    = $plan['bh'] / 2;
		$cx       = (float) $rect['x'] + ( $position['x'] * (float) $rect['w'] );
		$cy       = (float) $rect['y'] + ( $position['y'] * (float) $rect['h'] );
		$minX     = (float) $rect['x'] + $pad + $halfW;
		$maxX     = (float) $rect['x'] + (float) $rect['w'] - $pad - $halfW;
		$minY     = (float) $rect['y'] + $pad + $halfH;
		$maxY     = (float) $rect['y'] + (float) $rect['h'] - $pad - $halfH;
		$clamp    = static function ( float $x, float $y ) use ( $minX, $maxX, $minY, $maxY, $rect, $halfW, $halfH ): array {
			$x = ( $minX <= $maxX ) ? max( $minX, min( $x, $maxX ) ) : ( (float) $rect['x'] + ( (float) $rect['w'] / 2 ) );
			$y = ( $minY <= $maxY ) ? max( $minY, min( $y, $maxY ) ) : ( (float) $rect['y'] + ( (float) $rect['h'] / 2 ) );
			return array( $x, $y );
		};
		list( $cx, $cy ) = $clamp( $cx, $cy );
		$tail = self::tailPosition( $panel );
		if ( null !== $tail ) {
			// 話者（しっぽの先＝口元の想定位置）に吹き出しが被る場合は、話者から離れる方向へ移す。
			$tx = (float) $rect['x'] + ( $tail['x'] * (float) $rect['w'] );
			$ty = (float) $rect['y'] + ( $tail['y'] * (float) $rect['h'] );
			list( $cx, $cy ) = Placement::avoid( $cx, $cy, $tx, $ty, $halfW, $halfH, $shape, $clamp );
		}

		$line = max( 2, (int) round( $shortSide * 0.008 ) );
		Shapes::draw( $image, $shape, $cx, $cy, $halfW, $halfH, $line, $white, $black );
		if ( null !== $tail ) {
			self::drawTail( $image, $cx, $cy, $halfW, $halfH, $rect, $tail, $plan['size'], $white, $black, $shape );
		}
		self::drawText( $image, $plan, $cx, $cy, $font, $black );
		return true;
	}

	/**
	 * 縦書きのレイアウト（列・1 列の文字数・吹き出しの大きさ）を求める（収まらなければ null）。
	 *
	 * 吹き出しの形（ellipse / round / burst）で内側の余白が変わるため、形ごとに収まる容量を計算する。
	 * 列は均等に分割し（`ceil(文字数/1列容量)`）、列数を抑えて縦書きらしく見せる。
	 *
	 * @param string[] $chars 文字の配列。
	 * @param int      $size  フォントサイズ（px）。
	 * @param float    $maxW  吹き出しの最大幅。
	 * @param float    $maxH  吹き出しの最大高さ。
	 * @param string   $shape 形（ellipse / round / burst）。
	 * @return array|null
	 */
	private static function planVertical( array $chars, int $size, float $maxW, float $maxH, string $shape = 'ellipse' ): ?array {
		$advance  = max( 1, (int) ceil( $size * 1.14 ) );
		$colWidth = max( 1, (int) ceil( $size * 1.28 ) );
		$round    = ( Shapes::ROUND === $shape );
		$padX     = $round ? max( 10, (int) round( $size * 0.6 ) ) : 0;
		$padY     = $round ? max( 8, (int) round( $size * 0.5 ) ) : 0;
		$innerW   = $round ? ( $maxW - ( 2 * $padX ) ) : ( $maxW * self::INNER_RATIO );
		$innerH   = $round ? ( $maxH - ( 2 * $padY ) ) : ( $maxH * self::INNER_RATIO );
		$colsFit  = (int) floor( $innerW / $colWidth );
		$perCol   = (int) floor( $innerH / $advance );
		if ( $colsFit < 1 || $perCol < 1 ) {
			return null;
		}
		if ( count( $chars ) > ( $colsFit * $perCol ) ) {
			return null;
		}
		$total   = count( $chars );
		$cols    = (int) ceil( $total / $perCol );
		$columns = array();
		$offset  = 0;
		for ( $ci = 0; $ci < $cols; $ci++ ) {
			$remaining = $total - $offset;
			$colsLeft  = $cols - $ci;
			$take      = (int) ceil( $remaining / $colsLeft );
			$columns[] = array_slice( $chars, $offset, $take );
			$offset   += $take;
		}
		$longest = 0;
		foreach ( $columns as $column ) {
			$longest = max( $longest, count( $column ) );
		}
		if ( $round ) {
			$bw = ( $cols * $colWidth ) + ( 2 * $padX );
			$bh = ( $longest * $advance ) + ( 2 * $padY );
		} else {
			$bw = (int) ceil( ( $cols * $colWidth ) / self::INNER_RATIO ) + 4;
			$bh = (int) ceil( ( $longest * $advance ) / self::INNER_RATIO ) + 4;
		}
		$bw = max( 48, $bw );
		$bh = max( 36, $bh );
		if ( $bw > ( $maxW + 0.5 ) || $bh > ( $maxH + 0.5 ) ) {
			return null;
		}
		return array(
			'columns'   => $columns,
			'size'      => $size,
			'advance'   => $advance,
			'col_width' => $colWidth,
			'bw'        => $bw,
			'bh'        => $bh,
			'shape'     => $shape,
			'cols'      => $cols,
			'rows'      => $longest,
		);
	}

	/**
	 * 収まらないセリフを末尾の … で切り詰めてレイアウトする。
	 *
	 * @param string[] $chars 文字の配列。
	 * @param int      $size  フォントサイズ（px）。
	 * @param float    $maxW  吹き出しの最大幅。
	 * @param float    $maxH  吹き出しの最大高さ。
	 * @param string   $shape 形（ellipse / round / burst）。
	 * @return array|null
	 */
	private static function planTruncated( array $chars, int $size, float $maxW, float $maxH, string $shape = 'ellipse' ): ?array {
		$advance  = max( 1, (int) ceil( $size * 1.14 ) );
		$colWidth = max( 1, (int) ceil( $size * 1.28 ) );
		$round    = ( Shapes::ROUND === $shape );
		$padX     = $round ? max( 10, (int) round( $size * 0.6 ) ) : 0;
		$padY     = $round ? max( 8, (int) round( $size * 0.5 ) ) : 0;
		$innerW   = $round ? ( $maxW - ( 2 * $padX ) ) : ( $maxW * self::INNER_RATIO );
		$innerH   = $round ? ( $maxH - ( 2 * $padY ) ) : ( $maxH * self::INNER_RATIO );
		$colsFit  = (int) floor( $innerW / $colWidth );
		$perCol   = (int) floor( $innerH / $advance );
		$capacity = $colsFit * $perCol;
		if ( $capacity < 2 ) {
			return null;
		}
		$cut   = array_slice( $chars, 0, $capacity - 1 );
		$cut[] = '…';
		return self::planVertical( $cut, $size, $maxW, $maxH, $shape );
	}

	/**
	 * 吹き出しのしっぽ（白い三角・黒枠）を描く。
	 *
	 * 先端が吹き出しの内側にある場合は描かない（0）。吹き出し本体を描いた後に呼び、
	 * 付け根の部分を白で塗ってから 2 辺を黒線で描く。長さは吹き出しの短辺の 22.5%（最小 8px）に抑える
	 * （話者の顔まで届いて目や鼻を隠さない）。
	 *
	 * @param resource|\GdImage $image 画像。
	 * @param float             $cx    吹き出しの中心 X。
	 * @param float             $cy    吹き出しの中心 Y。
	 * @param float             $halfW 吹き出しの半径 X。
	 * @param float             $halfH 吹き出しの半径 Y。
	 * @param array             $rect  コマの画素矩形。
	 * @param array             $tail  しっぽの先（コマ内の正規化座標）。
	 * @param int               $size  文字サイズ（未使用・互換のため残す）。
	 * @param int               $white 白の色番号。
	 * @param int               $black 黒の色番号。
	 * @param string            $shape 形（ellipse / round / burst）。
	 * @return void
	 */
	private static function drawTail( $image, float $cx, float $cy, float $halfW, float $halfH, array $rect, array $tail, int $size, int $white, int $black, string $shape = 'ellipse' ): void {
		$tipX = (float) $rect['x'] + ( (float) $tail['x'] * (float) $rect['w'] );
		$tipY = (float) $rect['y'] + ( (float) $tail['y'] * (float) $rect['h'] );
		$dx   = $tipX - $cx;
		$dy   = $tipY - $cy;
		if ( 0.0 === $dx && 0.0 === $dy ) {
			return;
		}
		if ( $halfW <= 0.0 || $halfH <= 0.0 ) {
			return;
		}
		$theta = atan2( $dy, $dx );
		$cos   = cos( $theta );
		$sin   = sin( $theta );
		$edge  = Shapes::edgeDistance( $shape, $halfW, $halfH, $theta );
		$dist  = sqrt( ( $dx * $dx ) + ( $dy * $dy ) );
		if ( $dist <= $edge ) {
			return;
		}
		$maxL = max( 8.0, min( $halfW * 2, $halfH * 2 ) * 0.225 );
		$len  = min( $dist - $edge - 2.0, $maxL );
		if ( $len < 3.0 ) {
			return;
		}
		$endX  = $cx + ( $cos * ( $edge + $len ) );
		$endY  = $cy + ( $sin * ( $edge + $len ) );
		$half  = 0.16; // 付け根の半角（rad・約 9°）。
		$grow  = 1.04;
		$steps = 6;
		// 塗りは吹き出しの中心まで含める（付け根の境界線が残らないようにする）。
		$points = array(
			(int) round( $cx ),
			(int) round( $cy ),
		);
		for ( $i = 0; $i <= $steps; $i++ ) {
			$a        = $theta - $half + ( ( 2 * $half * $i ) / $steps );
			$r        = Shapes::edgeDistance( $shape, $halfW, $halfH, $a ) * $grow;
			$points[] = (int) round( $cx + ( $r * cos( $a ) ) );
			$points[] = (int) round( $cy + ( $r * sin( $a ) ) );
		}
		$points[] = (int) round( $endX );
		$points[] = (int) round( $endY );
		imagefilledpolygon( $image, $points, $white );
		$ra = Shapes::edgeDistance( $shape, $halfW, $halfH, $theta - $half ) * $grow;
		$rb = Shapes::edgeDistance( $shape, $halfW, $halfH, $theta + $half ) * $grow;
		$sx = (int) round( $cx + ( $ra * cos( $theta - $half ) ) );
		$sy = (int) round( $cy + ( $ra * sin( $theta - $half ) ) );
		$ex = (int) round( $cx + ( $rb * cos( $theta + $half ) ) );
		$ey = (int) round( $cy + ( $rb * sin( $theta + $half ) ) );
		imagesetthickness( $image, 2 );
		imageline( $image, $sx, $sy, (int) round( $endX ), (int) round( $endY ), $black );
		imageline( $image, $ex, $ey, (int) round( $endX ), (int) round( $endY ), $black );
		imagesetthickness( $image, 1 );
	}

	/**
	 * 縦書きの文字を吹き出しの中央へ描く（列は右から左）。
	 *
	 * @param resource|\GdImage $image 画像。
	 * @param array             $plan  レイアウト。
	 * @param float             $cx    吹き出しの中心 X。
	 * @param float             $cy    吹き出しの中心 Y。
	 * @param string            $font  フォントの絶対パス。
	 * @param int               $black 黒の色番号。
	 * @return void
	 */
	private static function drawText( $image, array $plan, float $cx, float $cy, string $font, int $black ): void {
		$columns = $plan['columns'];
		$count   = count( $columns );
		$colW    = (float) $plan['col_width'];
		$advance = (float) $plan['advance'];
		$size    = (int) $plan['size'];
		foreach ( $columns as $ci => $column ) {
			$xCenter = $cx + ( ( ( $count - 1 ) / 2 ) - $ci ) * $colW;
			$inCol   = count( $column );
			foreach ( $column as $ri => $ch ) {
				if ( ' ' === $ch || '　' === $ch ) {
					continue;
				}
				$yCenter = $cy + ( $ri - ( ( $inCol - 1 ) / 2 ) ) * $advance;
				self::drawChar( $image, (string) $ch, $font, $size, $xCenter, $yCenter, $black );
			}
		}
	}

	/**
	 * 1 文字を指定の中心へ描く（グリフの外接矩形で中央揃え）。
	 *
	 * @param resource|\GdImage $image   画像。
	 * @param string            $ch      文字。
	 * @param string            $font    フォントの絶対パス。
	 * @param int               $size    フォントサイズ（px）。
	 * @param float             $xCenter 中心 X。
	 * @param float             $yCenter 中心 Y。
	 * @param int               $color   色番号。
	 * @return void
	 */
	private static function drawChar( $image, string $ch, string $font, int $size, float $xCenter, float $yCenter, int $color ): void {
		$bbox = imagettfbbox( $size, 0, $font, $ch );
		if ( ! is_array( $bbox ) ) {
			return;
		}
		$x = (int) round( $xCenter - ( ( $bbox[0] + $bbox[2] ) / 2 ) );
		$y = (int) round( $yCenter - ( ( $bbox[1] + $bbox[7] ) / 2 ) );
		imagettftext( $image, $size, 0, $x, $y, $color, $font, $ch );
	}
}



