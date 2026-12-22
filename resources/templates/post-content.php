<?php
/**
 * Art Studio の投稿本文テンプレート（A-5）。
 *
 * 実行コード（PostPublisher）がエスケープ済みの値を渡す。テンプレートは構造のみを持つ。
 *
 * @package Mangatica\ArtStudio
 *
 * @var string $work_title    作品のタイトル（esc_html 済み）。
 * @var string $episode_title エピソード（投稿）のタイトル（esc_html 済み）。
 * @var array  $pages     ページ画像一覧（no / url / alt / label / counter / prev / next。エスケープ済み）。
 * @var string $prev_label 前へリンクのラベル（esc_html 済み）。
 * @var string $next_label 次へリンクのラベル（esc_html 済み）。
 * @var string $summary   概要（esc_html 済み）。
 * @var array  $dialogues セリフ一覧（label / text とも esc_html 済み）。
 * @var string $notice    注意書き（esc_html 済み）。
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// phpcs:disable WordPress.Security.EscapeOutput.OutputNotEscaped -- 動的な値は PostPublisher がエスケープ済み。
?>
<?php if ( '' !== $work_title ) : ?>
<h2 class="mangatica-work-title"><?php echo $work_title; ?></h2>
<?php endif; ?>
<?php if ( '' !== $episode_title && $episode_title !== $work_title ) : ?>
<p class="mangatica-episode-title"><?php echo $episode_title; ?></p>
<?php endif; ?>
<?php foreach ( $pages as $mangatica_page ) : ?>
<figure class="wp-block-image size-large" id="mangatica-page-<?php echo (int) $mangatica_page['no']; ?>">
	<img src="<?php echo $mangatica_page['url']; ?>" alt="<?php echo $mangatica_page['alt']; ?>" />
	<?php if ( '' !== $mangatica_page['label'] ) : ?>
	<figcaption><?php echo $mangatica_page['label']; ?></figcaption>
	<?php endif; ?>
</figure>
<?php if ( $mangatica_page['prev'] || $mangatica_page['next'] ) : ?>
<nav class="mangatica-page-nav">
	<?php if ( $mangatica_page['prev'] ) : ?><a class="mangatica-page-prev" href="#mangatica-page-<?php echo (int) $mangatica_page['prev']; ?>"><?php echo $prev_label; ?></a><?php endif; ?>
	<span class="mangatica-page-counter"><?php echo $mangatica_page['counter']; ?></span>
	<?php if ( $mangatica_page['next'] ) : ?><a class="mangatica-page-next" href="#mangatica-page-<?php echo (int) $mangatica_page['next']; ?>"><?php echo $next_label; ?></a><?php endif; ?>
</nav>
<?php endif; ?>
<?php endforeach; ?>
<?php if ( '' !== $summary ) : ?>
<p><?php echo $summary; ?></p>
<?php endif; ?>
<?php if ( ! empty( $dialogues ) ) : ?>
<ul class="mangatica-dialogues">
<?php foreach ( $dialogues as $mangatica_dialogue ) : ?>
	<li><strong><?php echo $mangatica_dialogue['label']; ?></strong>: <?php echo $mangatica_dialogue['text']; ?></li>
<?php endforeach; ?>
</ul>
<?php endif; ?>
<p><small><?php echo $notice; ?></small></p>
