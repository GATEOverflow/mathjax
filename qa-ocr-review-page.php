<?php
/**
 * /ocr-review — questions whose image-to-text conversion failed AI validation, for editors to fix.
 */
class qa_ocr_review_page
{
	public function match_request($request)
	{
		return $request === 'ocr-review';
	}

	public function process_request($request)
	{
		require_once QA_INCLUDE_DIR . 'app/posts.php';
		require_once QA_INCLUDE_DIR . 'app/format.php';
		require_once QA_INCLUDE_DIR . 'util/string.php';

		$qa_content = qa_content_prepare();
		$qa_content['title'] = 'OCR Review Queue';
		if (qa_get_logged_in_level() < QA_USER_LEVEL_EDITOR) {
			$qa_content['error'] = 'Only editors can review converted questions.';
			return $qa_content;
		}
		qa_set_template('custom'); // so the math renderer loads
		qa_ocr_verify::ensureTable();

		$msg = '';
		$err = '';
		if (qa_is_http_post()) {
			$postid = (int)qa_post_text('postid');
			$row = qa_db_read_one_assoc(qa_db_query_sub('SELECT * FROM ^ocr_review WHERE postid=#', $postid), true);
			if (!qa_check_form_security_code('ocr-review', qa_post_text('code'))) {
				$err = qa_lang_html('misc/form_security_again');
			} elseif (!$row) {
				$err = 'Item not found.';
			} elseif (qa_post_text('do_apply') !== null) {
				$html = qa_sanitize_html((string)qa_post_text('html'), false, true);
				qa_post_set_content($postid, null, $row['original_content'] . $html, null, null, null, null, qa_get_logged_in_userid());
				qa_db_query_sub("UPDATE ^ocr_review SET status='fixed', converted_html=$, reviewed_by=#, updated=NOW() WHERE postid=#", $html, qa_get_logged_in_userid(), $postid);
				$msg = "Question #$postid updated.";
			} elseif (qa_post_text('do_fixed') !== null) {
				qa_db_query_sub("UPDATE ^ocr_review SET status='fixed', reviewed_by=#, updated=NOW() WHERE postid=#", qa_get_logged_in_userid(), $postid);
				$msg = "Question #$postid marked as fixed.";
			} elseif (qa_post_text('do_rerun') !== null) {
				$current = qa_db_read_one_value(qa_db_query_sub('SELECT content FROM ^posts WHERE postid=#', $postid), true);
				qa_db_query_sub("UPDATE ^ocr_review SET status='pending', attempts=0, issues=NULL, expected_content=$, reviewed_by=NULL, updated=NOW() WHERE postid=#", (string)$current, $postid);
				$msg = "Question #$postid queued for another automatic check.";
			}
		}

		$counts = qa_db_read_all_assoc(qa_db_query_sub('SELECT status, COUNT(*) n FROM ^ocr_review GROUP BY status'), 'status');
		$n = function ($s) use ($counts) { return (int)($counts[$s]['n'] ?? 0); };
		$items = qa_db_read_all_assoc(qa_db_query_sub(
			"SELECT r.*, p.title, p.content AS current_content FROM ^ocr_review r LEFT JOIN ^posts p ON p.postid = r.postid
			 WHERE r.status='needs_review' ORDER BY r.updated LIMIT 30"
		));
		$code = qa_get_form_security_code('ocr-review');

		$h = '<style>
			.ocr-card{border:1px solid rgba(128,128,128,.35);border-radius:8px;padding:12px;margin:0 0 18px}
			.ocr-cols{display:grid;grid-template-columns:1fr 1fr;gap:14px}
			@media(max-width:800px){.ocr-cols{grid-template-columns:1fr}}
			.ocr-cols img{max-width:100%;height:auto}
			.ocr-issues{background:#fff4e5;color:#663c00;border-radius:6px;padding:8px 12px 8px 28px;margin:8px 0}
			.ocr-preview{border:1px dashed rgba(128,128,128,.5);padding:8px;border-radius:6px;overflow:auto}
			.ocr-card textarea{width:100%;box-sizing:border-box;min-height:160px;font-family:monospace;font-size:12px}
			.ocr-actions{display:flex;gap:8px;flex-wrap:wrap;align-items:center;margin-top:8px}
			.ocr-msg{padding:8px 12px;border-radius:6px;margin-bottom:12px;background:#e8f5e9}
			.ocr-err{background:#fdecea}
			.ocr-warn{color:#b00020;font-size:13px}
		</style>';
		if ($msg !== '')
			$h .= '<div class="ocr-msg">' . qa_html($msg) . '</div>';
		if ($err !== '')
			$h .= '<div class="ocr-msg ocr-err">' . $err . '</div>';
		$h .= '<p>Needs review: <b>' . $n('needs_review') . '</b> &middot; Waiting for the automatic check: ' . ($n('pending') + $n('processing'))
			. ' &middot; Verified automatically: ' . $n('verified') . ' &middot; Fixed by editors: ' . $n('fixed') . '</p>';
		if (!$items)
			$h .= '<p><em>Nothing to review.</em></p>';

		foreach ($items as $it) {
			$pid = (int)$it['postid'];
			$title = (string)$it['title'];
			$qurl = qa_path_html(qa_q_request($pid, $title));
			$editurl = qa_path_html(qa_q_request($pid, $title), ['state' => 'edit-' . $pid]);
			preg_match_all('/<img\b[^>]*>/i', $it['original_content'], $imgs);
			$issues = json_decode((string)$it['issues'], true) ?: [(string)$it['issues']];
			$proposed = (string)$it['converted_html'];
			$edited = $it['current_content'] !== null && $it['current_content'] !== $it['expected_content'];

			$h .= '<div class="ocr-card"><div><a href="' . $qurl . '"><b>' . qa_html($title) . '</b></a> (#' . $pid . ')</div>';
			$h .= '<ul class="ocr-issues">';
			foreach ($issues as $is)
				$h .= '<li>' . qa_html($is) . '</li>';
			$h .= '</ul><div class="ocr-cols"><div><div><b>Original image</b></div>' . qa_sanitize_html(implode('<br>', $imgs[0]), false, true) . '</div>';
			$h .= '<div><div><b>Proposed text</b></div><div class="ocr-preview">' . ($proposed !== '' ? qa_sanitize_html($proposed, false, true) : '<em>No proposal — edit the question directly.</em>') . '</div></div></div>';
			$h .= '<form method="post"><input type="hidden" name="code" value="' . qa_html($code) . '"><input type="hidden" name="postid" value="' . $pid . '">';
			$h .= '<details' . ($proposed !== '' ? '' : ' open') . '><summary>Edit proposed HTML</summary><textarea name="html">' . qa_html($proposed) . '</textarea></details>';
			$h .= '<div class="ocr-actions"><button type="submit" name="do_apply" value="1">Apply text to question</button>'
				. '<a href="' . $editurl . '" target="_blank">Edit question</a>'
				. '<button type="submit" name="do_fixed" value="1">Mark as fixed</button>'
				. '<button type="submit" name="do_rerun" value="1">Re-run automatic check</button>';
			if ($edited)
				$h .= '<span class="ocr-warn">The question was edited after OCR; applying replaces its text with the image(s) + the HTML above.</span>';
			$h .= '</div></form></div>';
		}

		$qa_content['custom'] = $h;
		return $qa_content;
	}
}
