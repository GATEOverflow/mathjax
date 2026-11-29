<?php
/**
 * AI validation of image-to-text conversion for question images.
 *
 * After Mathpix OCR a post is queued here. A background worker (ocr-verify-cli.php) then
 *  1. asks Gemini to turn image + Mathpix text into site-formatted HTML, with bounding boxes for figures,
 *  2. crops those figures into new blobs,
 *  3. asks Gemini (separately) whether the original image and the converted content match,
 *  4. runs local format checks.
 * Posts that pass are updated; anything else goes to the /ocr-review queue for an editor.
 */

if (!defined('QA_VERSION')) {
	header('Location: ../../');
	exit;
}

class qa_ocr_verify
{
	const MAX_ATTEMPTS = 3;

	const CONVENTIONS = <<<'TXT'
Site formatting conventions (GATE Overflow, a Question2Answer site rendered with MathJax):
- Output an HTML fragment only (no <html>/<body>, no markdown, no ``` fences).
- Paragraphs in <p>...</p>; use <br> only for line breaks inside a paragraph.
- ALL mathematics in LaTeX: inline $...$, displayed $$...$$. Variables, numbers in formulas, sets, matrices, subscripts and Greek letters go inside math. Inside HTML, write < and > in math as \lt and \gt (never raw < or >).
- Multiple-choice options as <ol style="list-style-type:upper-alpha"><li>...</li>...</ol> without the "(A)" / "A." labels. Statements labelled I, II, III, ... as <ol style="list-style-type:upper-roman"><li>...</li></ol>; i, ii, iii as lower-roman.
- Tables as <table border="1" cellpadding="4" style="border-collapse:collapse;"><tbody><tr><td>...</td></tr></tbody></table> with every cell transcribed; use colspan/rowspan when cells are merged; math in cells uses $...$.
- Program code verbatim inside <pre class="prettyprint linenums lang-c_cpp" data-pbcklang="c_cpp" data-pbcktabsize="4">...</pre> (use lang-java / lang-py etc. as appropriate), HTML-escaped (&lt; &gt; &amp;), keeping indentation.
- Figures, graphs, circuit/logic diagrams, automata, trees, plots and any picture that cannot be faithfully written as text/LaTeX/table: do NOT describe or redraw them; put the placeholder [[FIGURE:n]] where the figure belongs and give its bounding box. Small expressions or simple tables must be transcribed, not cropped.
- Do not include question numbers, marks ("(2 Marks)"), exam headers, watermarks, page numbers or the answer.
- Transcribe exactly: do not fix, simplify, solve or reword the question.
TXT;

	public static function ensureTable()
	{
		static $done = false;
		if ($done)
			return;
		qa_db_query_sub(
			'CREATE TABLE IF NOT EXISTS ^ocr_review (
				postid INT UNSIGNED NOT NULL PRIMARY KEY,
				status ENUM(\'pending\',\'processing\',\'verified\',\'needs_review\',\'fixed\') NOT NULL DEFAULT \'pending\',
				original_content MEDIUMTEXT NOT NULL,
				expected_content MEDIUMTEXT NOT NULL,
				mathpix_text MEDIUMTEXT NULL,
				converted_html MEDIUMTEXT NULL,
				issues MEDIUMTEXT NULL,
				attempts TINYINT UNSIGNED NOT NULL DEFAULT 0,
				created DATETIME NOT NULL,
				updated DATETIME NOT NULL,
				reviewed_by INT UNSIGNED NULL,
				KEY status (status, updated)
			) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4'
		);
		$done = true;
	}

	/** Queue a post whose content was just extended with Mathpix text. */
	public static function enqueue($postid, $originalContent, array $mathpixTexts, $currentContent)
	{
		if (!$postid || !preg_match('/<img\b/i', $originalContent))
			return;
		self::ensureTable();
		qa_db_query_sub(
			'INSERT INTO ^ocr_review (postid, status, original_content, expected_content, mathpix_text, converted_html, issues, attempts, created, updated)
			 VALUES (#, \'pending\', $, $, $, NULL, NULL, 0, NOW(), NOW())
			 ON DUPLICATE KEY UPDATE status=\'pending\', original_content=VALUES(original_content), expected_content=VALUES(expected_content),
			   mathpix_text=VALUES(mathpix_text), converted_html=NULL, issues=NULL, attempts=0, updated=NOW(), reviewed_by=NULL',
			$postid, $originalContent, $currentContent, implode("\n\n---\n\n", $mathpixTexts)
		);
	}

	/** Process up to $limit queued posts. Returns a summary line. */
	public static function runQueue($limit = 20)
	{
		self::ensureTable();
		// rows left in 'processing' by a crashed run
		qa_db_query_sub("UPDATE ^ocr_review SET status='pending' WHERE status='processing' AND updated < NOW() - INTERVAL 30 MINUTE");
		$ids = qa_db_read_all_values(qa_db_query_sub("SELECT postid FROM ^ocr_review WHERE status='pending' ORDER BY created LIMIT #", $limit));
		$stats = ['verified' => 0, 'needs_review' => 0, 'retry' => 0];
		foreach ($ids as $postid)
			$stats[self::processPost((int)$postid)]++;
		return count($ids) . " processed: {$stats['verified']} verified, {$stats['needs_review']} need review, {$stats['retry']} will retry";
	}

	/** @return string verified | needs_review | retry */
	public static function processPost($postid)
	{
		require_once QA_INCLUDE_DIR . 'app/posts.php';
		require_once QA_INCLUDE_DIR . 'app/blobs.php';
		require_once QA_INCLUDE_DIR . 'db/selects.php';

		$row = qa_db_read_one_assoc(qa_db_query_sub('SELECT * FROM ^ocr_review WHERE postid=#', $postid), true);
		if (!$row)
			return 'retry';
		qa_db_query_sub("UPDATE ^ocr_review SET status='processing', attempts=attempts+1, updated=NOW() WHERE postid=#", $postid);

		$post = qa_db_read_one_assoc(qa_db_query_sub('SELECT postid, type, title, content, tags, format FROM ^posts WHERE postid=#', $postid), true);
		if (!$post)
			return self::flag($postid, null, ['Post no longer exists.']);

		try {
			$images = self::loadImages($row['original_content']);
			if (!$images)
				return self::flag($postid, null, ['Could not read the question image(s).']);

			$conv = self::convert($post, $images, (string)$row['mathpix_text']);
			$html = trim((string)($conv['html'] ?? ''));
			if ($html === '')
				throw new RuntimeException('Converter returned no HTML.');

			$issues = [];
			foreach ((array)($conv['uncertain'] ?? []) as $u)
				if (trim((string)$u) !== '')
					$issues[] = 'Converter unsure: ' . $u;

			[$html, $crops, $cropIssues] = self::insertFigures($html, (array)($conv['figures'] ?? []), $images, $post['title']);
			$issues = array_merge($issues, $cropIssues, self::formatIssues($html, (string)($conv['question_type'] ?? '')));

			$check = self::verify($images, $crops, $html);
			if (($check['verdict'] ?? '') !== 'match')
				$issues[] = 'Verifier: converted content does not match the image.';
			foreach ((array)($check['issues'] ?? []) as $it) {
				$sev = strtolower((string)($it['severity'] ?? 'major'));
				if ($sev !== 'minor')
					$issues[] = 'Verifier: ' . trim(($it['where'] ?? '') . ' — ' . ($it['detail'] ?? ''), ' —');
			}

			$html = qa_sanitize_html($html, false, true);
			if ($issues)
				return self::flag($postid, $html, $issues);

			// don't overwrite an edit made after OCR
			if ($post['content'] !== $row['expected_content'])
				return self::flag($postid, $html, ['The question was edited after OCR, so the validated text was not applied automatically.']);

			$newContent = $row['original_content'] . $html;
			qa_post_set_content($postid, null, $newContent);
			qa_db_query_sub("UPDATE ^ocr_review SET status='verified', converted_html=$, issues=NULL, updated=NOW() WHERE postid=#", $html, $postid);
			return 'verified';
		} catch (Throwable $e) {
			$attempts = (int)$row['attempts'] + 1;
			if ($attempts >= self::MAX_ATTEMPTS)
				return self::flag($postid, null, ['Automatic check failed: ' . $e->getMessage()]);
			qa_db_query_sub("UPDATE ^ocr_review SET status='pending', issues=$, updated=NOW() WHERE postid=#", 'Last error: ' . $e->getMessage(), $postid);
			return 'retry';
		}
	}

	private static function flag($postid, $html, array $issues)
	{
		qa_db_query_sub(
			"UPDATE ^ocr_review SET status='needs_review', converted_html=COALESCE($, converted_html), issues=$, updated=NOW() WHERE postid=#",
			$html, json_encode(array_values($issues), JSON_UNESCAPED_UNICODE), $postid
		);
		return 'needs_review';
	}

	/** Question images from post HTML: [['url', 'data', 'mime', 'w', 'h']] */
	public static function loadImages($content)
	{
		preg_match_all('/<img\b[^>]*\bsrc\s*=\s*["\']([^"\']+)["\']/i', $content, $m);
		$out = [];
		foreach (array_unique($m[1]) as $src) {
			$url = html_entity_decode($src, ENT_QUOTES);
			$data = null;
			if (preg_match('/[?&]qa_blobid=(\d+)/', $url, $bm)) {
				require_once QA_INCLUDE_DIR . 'app/blobs.php';
				$blob = qa_read_blob($bm[1]);
				$data = $blob['content'] ?? null;
			}
			if ($data === null && preg_match('#^https?://#i', $url)) {
				$ch = curl_init($url);
				curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => true, CURLOPT_TIMEOUT => 30, CURLOPT_MAXFILESIZE => 15 << 20]);
				$data = curl_exec($ch);
				if (curl_getinfo($ch, CURLINFO_HTTP_CODE) !== 200)
					$data = null;
				curl_close($ch);
			}
			$info = $data ? @getimagesizefromstring($data) : false;
			if (!$info)
				continue;
			$out[] = ['url' => $url, 'data' => $data, 'mime' => $info['mime'], 'w' => $info[0], 'h' => $info[1]];
		}
		return $out;
	}

	private static function convert(array $post, array $images, $mathpix)
	{
		$prompt = "You convert scanned exam questions into HTML for a Q&A website.\n\n" . self::CONVENTIONS . "\n\n"
			. "Question title: " . $post['title'] . "\nTags: " . $post['tags'] . "\n\n"
			. "OCR text from Mathpix (may contain errors, missed tables/figures or broken formatting; the IMAGE is the source of truth):\n<<<\n" . $mathpix . "\n>>>\n\n"
			. "There are " . count($images) . " image(s), numbered from 0 in the order given.\n"
			. "Reply with JSON only:\n"
			. "{\"html\": \"question body HTML following the conventions, with [[FIGURE:n]] placeholders\",\n"
			. " \"figures\": [{\"n\": 1, \"image\": 0, \"box_2d\": [ymin, xmin, ymax, xmax] (0-1000 normalised, include axis labels/legends/captions of the figure), \"label\": \"short alt text, under 12 words\"}],\n"
			. " \"question_type\": \"mcq\" | \"msq\" | \"numerical\" | \"descriptive\",\n"
			. " \"uncertain\": [\"anything you could not read with certainty; empty if none\"]}";
		$res = self::gemini(self::model('convert'), $prompt, array_map(function ($i) { return ['mime' => $i['mime'], 'data' => $i['data']]; }, $images));
		if (!is_array($res))
			throw new RuntimeException('Converter reply was not valid JSON.');
		return $res;
	}

	private static function verify(array $images, array $crops, $html)
	{
		$prompt = "You are checking a transcription of an exam question for errors. The first " . count($images) . " image(s) are the ORIGINAL question; on the site they are shown above the transcription, so a figure that is the whole image need not be repeated."
			. ($crops ? " The next " . count($crops) . " image(s) are figures cropped from it, in the order of the <img> tags in the HTML." : "")
			. "\n\nTranscription (HTML; math is LaTeX between \$ signs; <img> tags are the cropped figures):\n<<<\n" . $html . "\n>>>\n\n"
			. "Compare carefully, character by character for math and numbers. Report as major: any missing, extra or changed word, number, symbol, sub/superscript, operator, option or table cell; "
			. "wrong option order; a figure that is missing, cut off, or includes unrelated content; text that was cropped as a figure instead of transcribed when it was plain text; content that would not render (broken LaTeX). "
			. "Formatting-only differences (line breaks, font, spacing, option labels removed, question numbers/marks omitted) are minor or not issues.\n"
			. "Reply with JSON only: {\"verdict\": \"match\" | \"mismatch\", \"issues\": [{\"severity\": \"major\" | \"minor\", \"where\": \"...\", \"detail\": \"...\"}]}";
		$imgs = [];
		foreach ($images as $i)
			$imgs[] = ['mime' => $i['mime'], 'data' => $i['data']];
		foreach ($crops as $c)
			$imgs[] = ['mime' => 'image/png', 'data' => $c];
		$res = self::gemini(self::model('verify'), $prompt, $imgs);
		if (!is_array($res))
			throw new RuntimeException('Verifier reply was not valid JSON.');
		return $res;
	}

	/** Replace [[FIGURE:n]] with cropped figure blobs. @return [html, crop PNG bytes in order, issues] */
	private static function insertFigures($html, array $figures, array $images, $title)
	{
		$issues = [];
		$crops = [];
		$byN = [];
		foreach ($figures as $f)
			$byN[(int)($f['n'] ?? 0)] = $f;
		$used = 0;

		$html = preg_replace('#<p>\s*(\[\[FIGURE:\d+\]\])\s*</p>#i', '$1', $html);
		$html = preg_replace_callback('/\[\[FIGURE:(\d+)\]\]/', function ($m) use (&$issues, &$crops, &$used, $byN, $images, $title) {
			$f = $byN[(int)$m[1]] ?? null;
			$img = $f ? ($images[(int)($f['image'] ?? 0)] ?? null) : null;
			$box = $f['box_2d'] ?? null;
			if (!$img || !is_array($box) || count($box) !== 4) {
				$issues[] = "Figure {$m[1]}: no usable bounding box.";
				return '';
			}
			[$y0, $x0, $y1, $x1] = array_map('floatval', $box);
			$pad = 15; // of 1000, so labels at the edge are not cut
			$x0 = max(0, $x0 - $pad); $y0 = max(0, $y0 - $pad); $x1 = min(1000, $x1 + $pad); $y1 = min(1000, $y1 + $pad);
			if ($x1 - $x0 < 30 || $y1 - $y0 < 30) {
				$issues[] = "Figure {$m[1]}: bounding box too small.";
				return '';
			}
			$used++;
			// the whole image is the figure: the original image is already shown above the text
			if (($x1 - $x0) * ($y1 - $y0) >= 850000)
				return '';
			$src = @imagecreatefromstring($img['data']);
			if (!$src) {
				$issues[] = "Figure {$m[1]}: could not crop the image.";
				return '';
			}
			$rect = ['x' => (int)round($x0 / 1000 * $img['w']), 'y' => (int)round($y0 / 1000 * $img['h']),
				'width' => (int)round(($x1 - $x0) / 1000 * $img['w']), 'height' => (int)round(($y1 - $y0) / 1000 * $img['h'])];
			$crop = imagecrop($src, $rect);
			imagedestroy($src);
			if (!$crop) {
				$issues[] = "Figure {$m[1]}: could not crop the image.";
				return '';
			}
			ob_start();
			imagepng($crop, null, 9);
			$png = ob_get_clean();
			imagedestroy($crop);
			$blobid = qa_create_blob($png, 'png', 'figure-' . $m[1] . '.png');
			if (!$blobid) {
				$issues[] = "Figure {$m[1]}: could not save the cropped image.";
				return '';
			}
			$crops[] = $png;
			$alt = mb_substr(trim((string)($f['label'] ?? '')), 0, 120) ?: $title . ' figure ' . $m[1];
			return '<p style="text-align:center"><img alt="' . qa_html($alt) . '" src="' . qa_html(qa_get_blob_url($blobid, true)) . '"></p>';
		}, $html);

		if ($used < count($figures))
			$issues[] = 'Some figures returned by the converter were not placed in the text.';
		return [$html, $crops, array_unique($issues)];
	}

	/** Cheap structural checks on the converted HTML. */
	public static function formatIssues($html, $type)
	{
		$issues = [];
		foreach (['p', 'ol', 'ul', 'li', 'table', 'tr', 'td', 'th', 'pre', 'sub', 'sup', 'b', 'i', 'strong', 'em'] as $tag) {
			$open = preg_match_all('#<' . $tag . '\b[^>]*>#i', $html);
			$close = preg_match_all('#</' . $tag . '\s*>#i', $html);
			if ($open !== $close)
				$issues[] = "Unbalanced <$tag> tags ($open opened, $close closed).";
		}
		$noCode = preg_replace('#<pre\b.*?</pre>#is', '', $html);
		$noCode = str_replace(['\\$', '$$'], ['', ''], $noCode);
		if (substr_count($noCode, '$') % 2)
			$issues[] = 'Unbalanced $ math delimiters.';
		if (preg_match('/\$[^$]*<(?![\/a-z!])[^$]*\$/i', $noCode))
			$issues[] = 'Raw "<" inside math (should be \\lt).';
		if (strpos($html, '```') !== false)
			$issues[] = 'Markdown code fence in HTML.';
		if (in_array($type, ['mcq', 'msq'], true)) {
			if (!preg_match('#<ol[^>]*upper-alpha[^>]*>(.*?)</ol>#is', $html, $om) || preg_match_all('#<li\b#i', $om[1]) < 2)
				$issues[] = 'Multiple-choice question without an options list (upper-alpha <ol>).';
		}
		return $issues;
	}

	private static function model($role)
	{
		return qa_opt('ocr_verify_model_' . $role) ?: 'gemini-2.5-pro';
	}

	/** Gemini generateContent with inline images and a JSON reply. */
	private static function gemini($model, $prompt, array $images)
	{
		$key = qa_opt('openai_gemini_api_key');
		if (!$key)
			throw new RuntimeException('Gemini API key not set (Admin > Plugins > OpenAI Integration).');
		$parts = [['text' => $prompt]];
		foreach ($images as $i)
			$parts[] = ['inlineData' => ['mimeType' => $i['mime'], 'data' => base64_encode($i['data'])]];
		$ch = curl_init('https://generativelanguage.googleapis.com/v1beta/models/' . rawurlencode($model) . ':generateContent');
		curl_setopt_array($ch, [
			CURLOPT_RETURNTRANSFER => true,
			CURLOPT_POST => true,
			CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'x-goog-api-key: ' . $key],
			CURLOPT_POSTFIELDS => json_encode([
				'contents' => [['role' => 'user', 'parts' => $parts]],
				'generationConfig' => ['temperature' => 0.1, 'responseMimeType' => 'application/json', 'maxOutputTokens' => 32768],
			]),
			CURLOPT_TIMEOUT => 300,
		]);
		$raw = curl_exec($ch);
		$code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
		$err = curl_error($ch);
		curl_close($ch);
		if ($raw === false)
			throw new RuntimeException('Gemini request failed: ' . $err);
		$resp = json_decode($raw, true);
		if ($code !== 200)
			throw new RuntimeException('Gemini HTTP ' . $code . ': ' . ($resp['error']['message'] ?? substr($raw, 0, 200)));
		$text = '';
		foreach ($resp['candidates'][0]['content']['parts'] ?? [] as $p)
			if (empty($p['thought']))
				$text .= $p['text'] ?? '';
		if ($text === '')
			throw new RuntimeException('Gemini returned no text (' . ($resp['candidates'][0]['finishReason'] ?? $resp['promptFeedback']['blockReason'] ?? 'unknown') . ').');
		$text = preg_replace('/^\s*```(?:json)?\s*|\s*```\s*$/', '', $text);
		return json_decode($text, true);
	}
}
