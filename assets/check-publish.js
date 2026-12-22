/**
 * Spam Word Blocker - Client-side Publish Checker
 * Shows instant popup modal when blocked words are detected
 * ONLY runs on post editor pages (no background load)
 */

(function($) {
	'use strict';
    var text = window.SBSPAMGUARDModalText || {"title": "Publishing blocked", "close": "Close", "cannot": "This post cannot be published.", "reason": "It contains blocked words.", "found": "Blocked words found:", "draft": "The post remains a draft until the blocked words are removed or edited.", "ok": "OK"};

	function sbspamguardLog() {}

	sbspamguardLog('Publish checker loaded');

	// Get blocked words from localized data
	const blockedWords = (window.sbspamguardData && window.sbspamguardData.words) || [];
	
	if (!blockedWords.length) {
		sbspamguardLog('No blocked words configured');
		return;
	}

	sbspamguardLog('Monitoring ' + blockedWords.length + ' blocked words');

	/**
	 * Build regex pattern from blocked words
	 */
	function buildRegex() {
		sbspamguardLog('Building regex pattern');
		const escaped = blockedWords.map(function(word) {
			// Escape regex special characters
			word = word.replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
			// Replace spaces with flexible whitespace matcher
			return word.replace(/\s+/g, '\\s+');
		});

		const pattern = '(?<![A-Za-z0-9_])(?:' + escaped.join('|') + ')(?![A-Za-z0-9_])';
		sbspamguardLog('Regex pattern built');
		return new RegExp(pattern, 'giu');
	}

	const regex = buildRegex();

	/**
	 * Get editor content (supports both Classic and Gutenberg)
	 */
	function getEditorContent() {
		sbspamguardLog('Getting editor content');
		let content = '';

		// Get title
		const titleField = document.getElementById('title') || document.querySelector('.editor-post-title__input');
		if (titleField) {
			content += ' ' + (titleField.value || titleField.textContent || '');
		}

		// Classic Editor
		if (typeof tinymce !== 'undefined' && tinymce.activeEditor && !tinymce.activeEditor.isHidden()) {
			content += ' ' + tinymce.activeEditor.getContent({format: 'text'});
			sbspamguardLog('Got content from Classic Editor');
		}

		// Gutenberg Editor
		if (typeof wp !== 'undefined' && wp.data && wp.data.select('core/editor')) {
			const editorContent = wp.data.select('core/editor').getEditedPostContent();
			if (editorContent) {
				// Strip HTML tags
				const div = document.createElement('template');
				div.innerHTML = editorContent;
				content += ' ' + (div.content.textContent || '');
				sbspamguardLog('Got content from Gutenberg Editor');
			}
		}

		// Fallback: try to get from content textarea
		const contentField = document.getElementById('content');
		if (contentField) {
			content += ' ' + contentField.value;
		}

		sbspamguardLog('Content length: ' + content.length);
		return content.toLowerCase();
	}

	/**
	 * Find blocked words in content
	 */
	function findBlockedWords(content) {
		sbspamguardLog('Searching for blocked words in content');
		const matches = content.match(regex);
		if (!matches) {
			sbspamguardLog('No matches found');
			return [];
		}

		// Get unique matches
		const unique = [...new Set(matches.map(m => m.trim().toLowerCase()))];
		sbspamguardLog('Found ' + unique.length + ' unique blocked words');
		return unique;
	}

	/**
	 * Create and show modal popup
	 */
	function showBlockedModal(blockedWords) {
		sbspamguardLog('Showing modal with blocked words: ' + blockedWords.join(', '));
		
		// Remove any existing modal
		$('.sbspamguard-modal-overlay').remove();

		// Build blocked words HTML
		let wordsHTML = '';
		blockedWords.forEach(function(word) {
			wordsHTML += '<span class="sbspamguard-blocked-word-tag">' + escapeHtml(word) + '</span>';
		});

		// Create modal HTML
		const modalHTML = `
			<div class="sbspamguard-modal-overlay">
				<div class="sbspamguard-modal">
					<div class="sbspamguard-modal-header">
						<h3 class="sbspamguard-modal-title">
							<span class="sbspamguard-modal-icon">⚠️</span>
							<span>${escapeHtml(text.title)}</span>
						</h3>
						<button class="sbspamguard-modal-close" type="button" aria-label="${escapeHtml(text.close)}">&times;</button>
					</div>
					<div class="sbspamguard-modal-body">
						<p class="sbspamguard-modal-message">
							<strong>${escapeHtml(text.cannot)}</strong> ${escapeHtml(text.reason)}
						</p>
						<div class="sbspamguard-blocked-words-list">
							<div class="sbspamguard-blocked-words-title">❌ ${escapeHtml(text.found)}</div>
							<div class="sbspamguard-blocked-words-items">
								${wordsHTML}
							</div>
						</div>
						<div class="sbspamguard-draft-notice">
							${escapeHtml(text.draft)}
						</div>
					</div>
					<div class="sbspamguard-modal-footer">
						<button class="sbspamguard-modal-btn sbspamguard-modal-btn-primary sbspamguard-modal-close" type="button">${escapeHtml(text.ok)}</button>
					</div>
				</div>
			</div>
		`;

		// Append to body
		$('body').append(modalHTML);
		sbspamguardLog('Modal appended to body');

		// Close modal on click
		$('.sbspamguard-modal-close, .sbspamguard-modal-overlay').on('click', function(e) {
			if (e.target === this) {
				sbspamguardLog('Modal close triggered');
				$('.sbspamguard-modal-overlay').fadeOut(200, function() {
					$(this).remove();
				});
			}
		});

		// Close on ESC key
		$(document).on('keydown.sbspamguardmodal', function(e) {
			if (e.key === 'Escape' || e.keyCode === 27) {
				sbspamguardLog('Modal closed via ESC key');
				$('.sbspamguard-modal-overlay').fadeOut(200, function() {
					$(this).remove();
				});
				$(document).off('keydown.sbspamguardmodal');
			}
		});

		sbspamguardLog('Modal displayed successfully');
	}

	/**
	 * Escape HTML to prevent XSS
	 */
	function escapeHtml(text) {
		const map = {
			'&': '&amp;',
			'<': '&lt;',
			'>': '&gt;',
			'"': '&quot;',
			"'": '&#039;'
		};
		return text.replace(/[&<>"']/g, function(m) { return map[m]; });
	}

	/**
	 * Check content before publish
	 */
	function checkBeforePublish(event) {
		sbspamguardLog('Checking content before publish...');

		const content = getEditorContent();
		if (!content || content.length < 3) {
			sbspamguardLog('No content to check');
			return true;
		}

		const foundWords = findBlockedWords(content);

		if (foundWords.length > 0) {
			sbspamguardLog('BLOCKED: Found ' + foundWords.length + ' words: ' + foundWords.join(', '));
			
			// Prevent publish
			event.preventDefault();
			event.stopImmediatePropagation();

			// Show modal
			showBlockedModal(foundWords);

			return false;
		}

		sbspamguardLog('Check passed - no blocked words found');
		return true;
	}

	/**
	 * Attach event listeners - ONLY on post editor
	 */
	$(document).ready(function() {
		sbspamguardLog('Attaching event listeners');

		// Classic Editor - Publish button
		$('#publish, #post-preview').on('click', function(e) {
			const $btn = $(this);
			if ($btn.attr('id') === 'publish') {
				sbspamguardLog('Classic Editor publish button clicked');
				return checkBeforePublish(e);
			}
		});

		// Gutenberg Editor - Publish button
		$(document).on('click', '.editor-post-publish-button, .editor-post-publish-panel__toggle', function(e) {
			sbspamguardLog('Gutenberg publish button clicked');
			return checkBeforePublish(e);
		});

		sbspamguardLog('Event listeners attached successfully');
	});

})(jQuery);