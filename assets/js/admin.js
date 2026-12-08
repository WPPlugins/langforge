/**
 * LangForge Admin JavaScript
 */

(function($) {
    'use strict';

    var LF_Admin = {
 // true after a successful QA Check render until the user
        // saves / dismisses the results or applies every suggestion. Used
        // by beforeunload to warn before the tab is closed or refreshed.
        qaResultsActive: false,

        init: function() {
            this.bindEvents();
            this.setupBeforeUnload();
        },

        bindEvents: function() {
            $(document).on('click', '.lf-create-translation', this.createTranslation);
            $(document).on('click', '.lf-link-translation', this.showLinkDialog);
            $(document).on('click', '.lf-unlink-btn', this.unlinkTranslation);
            $(document).on('click', '.lf-ai-translate-btn', this.aiTranslatePost);
            // Q228: "Mark as complete" of a partial translation finished by hand: the mark goes (no request to the AI, no charge).
            $(document).on('click', '.lf-partial-complete', this.markPartialComplete);
            $(document).on('click', '.lf-create-ai-translate', this.createAndAiTranslate);

            // Quick create from language column
            $(document).on('click', '.lf-col-trans--create', this.quickCreateFromColumn);

            // Term translation unlink
            $(document).on('click', '.avl-unlink-term-translation', this.unlinkTermTranslation);

            // QA Check
            $(document).on('click', '.lf-qa-check-btn', this.qaCheck);
            $(document).on('click', '.lf-qa-fix-btn', this.qaFix);
 // controlled reload when DOM sync couldn't find a matching
            // editor surface — server-side change IS saved, user just needs
            // to see it. Clear the unsaved-work flag first so WP's own
            // beforeunload handler doesn't prompt.
            $(document).on('click', '.lf-qa-reload-link', function(e) {
                e.preventDefault();
                LF_Admin.qaResultsActive = false;
                if (typeof window.tinymce !== 'undefined') {
                    try {
                        var ed = window.tinymce.get('content');
                        if (ed) ed.isNotDirty = true;
                    } catch (_) {}
                }
                window.location.reload();
            });
 // the "Dismiss" X button on the results panel clears
            // the unsaved flag so beforeunload stops nagging.
            $(document).on('click', '.lf-qa-dismiss', function() {
                LF_Admin.qaResultsActive = false;
                $(this).closest('.lf-qa-results').slideUp(200);
            });
        },

 // warn the user before leaving the page with unsaved AI QA
        // Check results. Fresh analysis costs credits to re-run.
        setupBeforeUnload: function() {
            $(window).on('beforeunload', function(e) {
                if (!LF_Admin.qaResultsActive) return;
                var msg = (window.langforgeAdmin && langforgeAdmin.strings && langforgeAdmin.strings.qaUnsaved)
                    ? langforgeAdmin.strings.qaUnsaved
                    : 'You have unsaved AI QA Check results. Leaving will lose them and re-running will spend AI credits.';
                (e || window.event).returnValue = msg;
                return msg;
            });
        },

        /**
 * Show credits exhausted message
 */
        showCreditsExhausted: function(data) {
            // Credits are one pool of the account that does not refill by itself: a date comes only for a
            // grandfathered quota, and the way on is the page where credits are bought (data.link, https only).
            // A free trial that cannot pay (data.trial) is not told that its account has no credits: it gets the
            // words the client wrote for it and the server's plan page, under "Choose a plan".
            var s = langforgeAdmin.strings || {};
            var msg, label;
            if (data.trial) {
                msg = (typeof data.message === 'string' && data.message) ? data.message
                    : (s.trialCreditsExhausted || 'Your free trial has too few credits left for this action. Connect a licence or choose a plan to keep using AI.');
                label = s.choosePlan || 'Choose a plan';
            } else {
                var resetDate = data.reset_date ? new Date(data.reset_date).toLocaleDateString() : '';
                msg = s.creditsExhausted || 'Your Avakode account has no credits left.';
                if (resetDate) msg += ' ' + (s.resetsOn || 'Resets on') + ' ' + resetDate + '.';
                label = s.buyCredits || 'Buy credits';
            }
            var link = (typeof data.link === 'string' && /^https:\/\//i.test(data.link)) ? data.link : '';
            if (!link) {
                this.toast(msg, 'error');
                return;
            }
            var $toast = $('<div class="avl-toast avl-toast--error"></div>').text(msg + ' ');
            $('<a target="_blank" rel="noopener noreferrer"></a>').attr('href', link).text(label).appendTo($toast);
            $('body').append($toast);
            // Longer than a plain toast: it carries a link to follow.
            setTimeout(function() {
                $toast.fadeOut(300, function() { $toast.remove(); });
            }, 8000);
        },

        /**
 * Show toast notification
 */
        toast: function(message, type) {
            type = type || 'success';
            var $toast = $('<div class="avl-toast avl-toast--' + type + '">' + message + '</div>');
            $('body').append($toast);
            setTimeout(function() {
                $toast.fadeOut(300, function() { $toast.remove(); });
            }, 3000);
        },

        /**
 * Go to the edit screen of a post the server has just created or changed.
 *
 * The server answers '' for the address when this user has no edit screen to go to (no right to edit
 * the post, or a post type without a screen). There is nowhere to go then: stay on this screen and
 * reload it, so it shows the new state, after a moment for the toast that was just shown to be read.
 * Never navigate to '' (the page itself) or to the word "null".
 */
        goToEdit: function(url) {
            if (typeof url === 'string' && url !== '') {
                window.location.href = url;
                return;
            }
            setTimeout(function() {
                window.location.reload();
            }, 1200);
        },

        /**
 * The address of the edit screen of a page that was created and not translated, marked so that the
 * screen looks for the flag the server left for it (LANGFORGE_Translation_Failures::render_created_notice):
 * the toast that told it goes away with this page when the button leaves for that screen. The mark only asks;
 * what the screen says comes from the flag, so a mark that nobody asked for says nothing.
 *
 * $code is the reason the server gave ('shortcodes_lost', 'credits_exhausted'); any other is 'failed'.
 * What is no address ('' when this user has no edit screen to go to) goes back as it came, for goToEdit.
 */
        failedEditUrl: function(url, code) {
            if (typeof url !== 'string' || url === '') {
                return url;
            }
            var why = (code === 'shortcodes_lost' || code === 'credits_exhausted') ? code : 'failed';
            return url + (url.indexOf('?') === -1 ? '?' : '&') + 'langforge_ai_failed=' + why;
        },

        createTranslation: function(e) {
            e.preventDefault();

            var $btn = $(this);
            var postId = $btn.data('post-id');
            var lang = $btn.data('lang');
            var originalText = $btn.text();

            $btn.prop('disabled', true).html('<span class="lf-spinner"></span>');

            $.ajax({
                url: langforgeAdmin.ajaxUrl,
                type: 'POST',
                data: {
                    action: 'langforge_create_translation',
                    nonce: langforgeAdmin.nonce,
                    post_id: postId,
                    language: lang
                },
                success: function(response) {
                    if (response.success) {
                        LF_Admin.toast(response.data.message || langforgeAdmin.strings.saved);
                        LF_Admin.goToEdit(response.data.edit_url);
                    } else {
                        LF_Admin.toast(response.data.message || langforgeAdmin.strings.error, 'error');
                        $btn.prop('disabled', false).text(originalText);
                    }
                },
                error: function() {
                    LF_Admin.toast(langforgeAdmin.strings.error, 'error');
                    $btn.prop('disabled', false).text(originalText);
                }
            });
        },

        showLinkDialog: function(e) {
            e.preventDefault();

            var $btn = $(this);
            var postId = $btn.data('post-id');
            var lang = $btn.data('lang');

            var targetId = prompt((langforgeAdmin.strings && langforgeAdmin.strings.linkPrompt) || 'Enter the Post ID to link as translation:');

            if (!targetId || isNaN(targetId)) {
                return;
            }

            // The label the server printed (translated, "Link"): put back as it was if the request fails.
            var originalHtml = $btn.html();

            $btn.prop('disabled', true).html('<span class="lf-spinner"></span>');

            $.ajax({
                url: langforgeAdmin.ajaxUrl,
                type: 'POST',
                data: {
                    action: 'langforge_link_translation',
                    nonce: langforgeAdmin.nonce,
                    post_id: postId,
                    target_post_id: parseInt(targetId),
                    language: lang
                },
                success: function(response) {
                    if (response.success) {
                        LF_Admin.toast(response.data.message || langforgeAdmin.strings.saved);
                        location.reload();
                    } else {
                        LF_Admin.toast(response.data.message || langforgeAdmin.strings.error, 'error');
                        $btn.prop('disabled', false).html(originalHtml);
                    }
                },
                error: function() {
                    LF_Admin.toast(langforgeAdmin.strings.error, 'error');
                    $btn.prop('disabled', false).html(originalHtml);
                }
            });
        },

        unlinkTranslation: function(e) {
            e.preventDefault();

            if (!confirm((langforgeAdmin.strings && langforgeAdmin.strings.unlinkConfirm) || 'Unlink this translation?')) {
                return;
            }

            var $btn = $(this);
            var postId = $btn.data('post-id');
            var lang = $btn.data('lang');

            $btn.prop('disabled', true);

            $.ajax({
                url: langforgeAdmin.ajaxUrl,
                type: 'POST',
                data: {
                    action: 'langforge_unlink_translation',
                    nonce: langforgeAdmin.nonce,
                    post_id: postId,
                    language: lang
                },
                success: function(response) {
                    if (response.success) {
                        LF_Admin.toast(response.data.message || langforgeAdmin.strings.saved);
                        location.reload();
                    } else {
                        LF_Admin.toast(response.data.message || langforgeAdmin.strings.error, 'error');
                        $btn.prop('disabled', false);
                    }
                },
                error: function() {
                    LF_Admin.toast(langforgeAdmin.strings.error, 'error');
                    $btn.prop('disabled', false);
                }
            });
        },

        /**
 * AI Translate an existing translation post
 */
        aiTranslatePost: function(e) {
            e.preventDefault();
            var $btn = $(this);
            // A request is out already (a double click): a second click would start a second paid translation.
            if ($btn.hasClass('loading')) return;
            var sourceId = $btn.data('source');
            var targetId = $btn.data('target');
            var sourceLang = $btn.data('source-lang');
            var targetLang = $btn.data('target-lang');

            if (!confirm(((langforgeAdmin.strings && langforgeAdmin.strings.aiTranslateConfirm) || 'AI translate this post to %s? This will overwrite the translation content.').replace('%s', targetLang.toUpperCase()))) return;

            $btn.addClass('loading');

            $.ajax({
                url: langforgeAdmin.ajaxUrl,
                type: 'POST',
                data: {
                    action: 'langforge_ai_translate_post',
                    nonce: langforgeAdmin.nonce,
                    source_id: sourceId,
                    target_id: targetId,
                    source_lang: sourceLang,
                    target_lang: targetLang
                },
                success: function(r) {
                    $btn.removeClass('loading');
                    if (r.success) {
                        LF_Admin.toast(r.data.message || (langforgeAdmin.strings && langforgeAdmin.strings.translationComplete) || 'Translation complete! Reloading...');
                        setTimeout(function(){ location.reload(); }, 1000);
                    } else if (r.data && r.data.error === 'credits_exhausted') {
                        // The credits ended in the middle: what was paid for is saved in the draft, which says so after the reload.
                        if (r.data.partial && r.data.partial.message) {
                            LF_Admin.toast(r.data.partial.message, 'error');
                        }
                        LF_Admin.showCreditsExhausted(r.data);
                        // The paid parts were written (Q228): the screen is loaded again, as after a whole translation. On the edit
                        // screen of the translation the form still holds the old text, and its "Save" would write over them; the box
                        // then says how far it got and offers "Buy credits". Held (nothing was written): the screen stays.
                        if (r.data.partial && !r.data.partial.held) {
                            setTimeout(function(){ location.reload(); }, 2500);
                        }
                    } else {
                        LF_Admin.toast(r.data.message || (langforgeAdmin.strings && langforgeAdmin.strings.translationFailed) || 'Translation failed.', 'error');
                    }
                },
                error: function() {
                    $btn.removeClass('loading');
                    LF_Admin.toast((langforgeAdmin.strings && langforgeAdmin.strings.aiTranslationFailed) || 'AI translation request failed.', 'error');
                }
            });
        },

        /**
 * Create translation + AI translate in one step
 */
        createAndAiTranslate: function(e) {
            e.preventDefault();
            var $btn = $(this);
            var postId = $btn.data('post-id');
            var lang = $btn.data('lang');
            var sourceLang = $btn.data('source-lang');

            $btn.prop('disabled', true).html('<span class="lf-spinner"></span> ' + ((langforgeAdmin.strings && langforgeAdmin.strings.creatingTranslating) || 'Creating + Translating...'));

            // Step 1: Create translation
            $.ajax({
                url: langforgeAdmin.ajaxUrl,
                type: 'POST',
                data: {
                    action: 'langforge_create_translation',
                    nonce: langforgeAdmin.nonce,
                    post_id: postId,
                    language: lang
                },
                success: function(r) {
                    if (r.success && r.data.post_id) {
                        // Step 2: AI translate
                        $.ajax({
                            url: langforgeAdmin.ajaxUrl,
                            type: 'POST',
                            data: {
                                action: 'langforge_ai_translate_post',
                                nonce: langforgeAdmin.nonce,
                                source_id: postId,
                                target_id: r.data.post_id,
                                source_lang: sourceLang,
                                target_lang: lang,
                                // The page was made a moment ago: if the AI fails, the server flags it for its edit screen,
                                // which the button leaves for (see failedEditUrl()). The AI button of an existing page does not say it.
                                after_create: 1
                            },
                            success: function(r2) {
                                if (r2.success) {
                                    LF_Admin.toast((langforgeAdmin.strings && langforgeAdmin.strings.createdAiTranslated) || 'Created + AI translated! Redirecting...');
                                    setTimeout(function() {
                                        LF_Admin.goToEdit(r.data.edit_url);
                                    }, 1000);
                                } else if (r2.data && r2.data.error === 'credits_exhausted') {
                                    LF_Admin.showCreditsExhausted(r2.data);
                                    LF_Admin.goToEdit(LF_Admin.failedEditUrl(r.data.edit_url, 'credits_exhausted'));
                                } else {
                                    LF_Admin.toast(((langforgeAdmin.strings && langforgeAdmin.strings.createdButFailed) || 'Created but translation failed:') + ' ' + (r2.data.message || ''), 'error');
                                    LF_Admin.goToEdit(LF_Admin.failedEditUrl(r.data.edit_url, r2.data && r2.data.error));
                                }
                            },
                            error: function() {
                                LF_Admin.toast((langforgeAdmin.strings && langforgeAdmin.strings.createdAiFailed) || 'Created but AI translation failed.', 'error');
                                LF_Admin.goToEdit(LF_Admin.failedEditUrl(r.data.edit_url, 'failed'));
                            }
                        });
                    } else {
                        LF_Admin.toast(r.data.message || (langforgeAdmin.strings && langforgeAdmin.strings.failedToCreate) || 'Failed to create translation.', 'error');
                        $btn.prop('disabled', false).html('<span class="dashicons dashicons-translation" style="font-size:14px;width:14px;height:14px;vertical-align:text-bottom;"></span> ' + ((langforgeAdmin.strings && langforgeAdmin.strings.createAiTranslateBtn) || 'Create + AI Translate'));
                    }
                },
                error: function() {
                    LF_Admin.toast((langforgeAdmin.strings && langforgeAdmin.strings.requestFailed) || 'Request failed.', 'error');
                    $btn.prop('disabled', false).html('<span class="dashicons dashicons-translation" style="font-size:14px;width:14px;height:14px;vertical-align:text-bottom;"></span> ' + ((langforgeAdmin.strings && langforgeAdmin.strings.createAiTranslateBtn) || 'Create + AI Translate'));
                }
            });
        },

        /**
 * Quick create translation from Language column in post list
 */
        quickCreateFromColumn: function(e) {
            e.preventDefault();
            var $link = $(this);
            var postId = $link.data('post-id');
            var lang = $link.data('lang');
            var nonce = $link.data('nonce');

            $link.text('...').css('pointer-events', 'none');

            $.ajax({
                url: langforgeAdmin.ajaxUrl,
                type: 'POST',
                data: {
                    action: 'langforge_create_translation',
                    nonce: nonce,
                    post_id: postId,
                    language: lang
                },
                success: function(r) {
                    if (r.success) {
                        // Created. Where there is no edit screen to go to ('') the list reloads and shows it.
                        LF_Admin.toast(r.data.message || (langforgeAdmin.strings && langforgeAdmin.strings.saved) || 'Saved');
                        LF_Admin.goToEdit(r.data.edit_url);
                    } else {
                        $link.text('+' + lang.toUpperCase()).css('pointer-events', '');
                        LF_Admin.toast(r.data.message || (langforgeAdmin.strings && langforgeAdmin.strings.error) || 'Error', 'error');
                    }
                },
                error: function() {
                    $link.text('+' + lang.toUpperCase()).css('pointer-events', '');
                }
            });
        },

        /**
 * QA Quality Check
 */
        qaCheck: function(e) {
            e.preventDefault();
            var $btn = $(this);
            var originalId = $btn.data('original');
            var translationId = $btn.data('translation');
            var sourceLang = $btn.data('source-lang');
            var targetLang = $btn.data('target-lang');
            var $results = $btn.closest('.lf-qa-section').find('.lf-qa-results');

            $btn.addClass('loading');
            $btn.find('.dashicons').removeClass('dashicons-yes-alt').addClass('dashicons-update');
            $results.hide().empty();

            $.ajax({
                url: langforgeAdmin.ajaxUrl,
                type: 'POST',
                data: {
                    action: 'langforge_qa_check',
                    nonce: langforgeAdmin.nonce,
                    original_id: originalId,
                    translation_id: translationId,
                    source_lang: sourceLang,
                    target_lang: targetLang
                },
                success: function(r) {
                    $btn.removeClass('loading');
                    $btn.find('.dashicons').removeClass('dashicons-update').addClass('dashicons-yes-alt');
                    if (r.success) {
                        LF_Admin.renderQAResults($results, r.data, translationId);
                        $results.slideDown(200);
 // fresh QA results — mark unsaved so beforeunload warns
                        LF_Admin.qaResultsActive = (r.data && r.data.issues && r.data.issues.length > 0);
                    } else {
                        LF_Admin.toast(r.data.message || (langforgeAdmin.strings && langforgeAdmin.strings.qaCheckFailed) || 'QA check failed.', 'error');
                        LF_Admin.qaResultsActive = false;
                    }
                },
                error: function() {
                    $btn.removeClass('loading');
                    $btn.find('.dashicons').removeClass('dashicons-update').addClass('dashicons-yes-alt');
                    LF_Admin.toast((langforgeAdmin.strings && langforgeAdmin.strings.qaCheckRequestFailed) || 'QA check request failed.', 'error');
                }
            });
        },

        /**
 * Render QA results
 */
        renderQAResults: function($container, data, translationId) {
            var score = data.score || 0;
            var scoreClass = score >= 80 ? 'lf-qa-score-high' : (score >= 60 ? 'lf-qa-score-medium' : 'lf-qa-score-low');

 // dismiss (X) clears the unsaved flag + hides the panel
            var html = '<button type="button" class="lf-qa-dismiss" title="' + ((langforgeAdmin.strings && langforgeAdmin.strings.dismissTitle) || 'Dismiss') + '" '
                + 'style="float:right;border:0;background:transparent;cursor:pointer;'
                + 'font-size:18px;color:#94a3b8;line-height:1;padding:2px 6px;">&times;</button>';
            html += '<div class="lf-qa-score-circle ' + scoreClass + '">' + score + '</div>';
            if (data.summary) {
                html += '<div class="lf-qa-summary">' + $('<span>').text(data.summary).html() + '</div>';
            }

            var typeLabels = (langforgeAdmin.strings && langforgeAdmin.strings.qaTypeLabels) || {
                'missing': 'Missing',
                'meaning_changed': 'Meaning',
                'tone_mismatch': 'Tone',
                'grammar': 'Grammar',
                'untranslated_chunk': 'Untranslated',
                'formatting_lost': 'Formatting'
            };

            if (data.issues && data.issues.length > 0) {
                $.each(data.issues, function(i, issue) {
                    html += '<div class="lf-qa-issue">';
                    html += '<div class="lf-qa-issue-header">';
                    html += '<span class="lf-qa-severity lf-qa-severity-' + issue.severity + '">' + issue.severity + '</span>';
                    html += '<span class="lf-qa-issue-type">' + (typeLabels[issue.type] || issue.type) + '</span>';
                    html += '</div>';
                    if (issue.original_segment) {
                        html += '<div class="lf-qa-issue-text"><strong>' + ((langforgeAdmin.strings && langforgeAdmin.strings.qaOriginalLabel) || 'Original:') + '</strong> ' + $('<span>').text(issue.original_segment).html() + '</div>';
                    }
                    if (issue.translation_segment) {
                        html += '<div class="lf-qa-issue-text"><strong>' + ((langforgeAdmin.strings && langforgeAdmin.strings.qaTranslationLabel) || 'Translation:') + '</strong> ' + $('<span>').text(issue.translation_segment).html() + '</div>';
                    }
                    if (issue.suggestion) {
                        html += '<div class="lf-qa-issue-text"><strong>' + ((langforgeAdmin.strings && langforgeAdmin.strings.qaSuggestionLabel) || 'Suggestion:') + '</strong> ' + $('<span>').text(issue.suggestion).html() + '</div>';
                        html += '<button type="button" class="lf-qa-fix-btn" data-translation-id="' + translationId + '" data-index="' + i + '"'
                            + ' data-translation-segment="' + $('<span>').text(issue.translation_segment || '').html().replace(/"/g, '&quot;') + '"'
                            + ' data-suggestion="' + $('<span>').text(issue.suggestion).html().replace(/"/g, '&quot;') + '"'
                            + '>' + ((langforgeAdmin.strings && langforgeAdmin.strings.fix) || 'Fix') + '</button>';
                    }
                    html += '</div>';
                });
            } else {
                html += '<div class="lf-qa-summary" style="color:#059669;font-weight:600;">' + ((langforgeAdmin.strings && langforgeAdmin.strings.noIssuesFound) || 'No issues found!') + '</div>';
            }

            $container.html(html);
        },

        /**
 * Sync classic post-edit UI with the server response after
 * applying a QA fix. The server already updated the DB (wp_update_post)
 * and returns { updated_field, new_value } — we just need to refresh
 * the inputs the user is looking at so the "Applied!" badge reflects
 * reality and the next Save doesn't clobber the fix with stale text.
 *
 * Covers:
 * - post_title → #title (plus title-prompt class dance)
 * - post_excerpt → #excerpt
 * - post_content → #content textarea + TinyMCE 'content' instance
 * (both Visual and Text modes)
 *
 * Returns true if at least one input was actually updated.
 */
        syncPostEditFromServer: function(data) {
            if (!data || !data.updated_field) return false;
            var v = (data.new_value == null ? '' : String(data.new_value));
            var touched = false;

            if (data.updated_field === 'post_title') {
                var $t = $('#title');
                if ($t.length) {
                    $t.val(v).trigger('input').trigger('change');
                    // WP's "Enter title here" prompt toggles classes; make sure
                    // it doesn't remain visually on top of the real title.
                    $('#title-prompt-text').addClass('screen-reader-text');
                    touched = true;
                }
            } else if (data.updated_field === 'post_excerpt') {
                var $e = $('#excerpt');
                if ($e.length) { $e.val(v).trigger('input').trigger('change'); touched = true; }
            } else if (data.updated_field === 'post_content') {
                // Classic editor — textarea is always the source of truth for
                // the Text tab and the form submission. TinyMCE is a separate
                // iframe that must be updated explicitly.
                var $c = $('#content');
                if ($c.length) { $c.val(v).trigger('input').trigger('change'); touched = true; }
                if (typeof window.tinymce !== 'undefined') {
                    try {
                        var ed = window.tinymce.get('content');
                        if (ed && !ed.isHidden()) {
                            ed.setContent(v);
                            ed.save();            // pushes iframe content → textarea
                            ed.isNotDirty = false; // so the next Save picks it up
                            touched = true;
                        }
                    } catch (err) { /* TinyMCE not ready — textarea alone is enough */ }
                }
                // Block editor (Gutenberg) path — covers new posts where the
                // classic textarea is present but hidden behind the block
                // editor. wp.data exposes an authoritative way to swap content.
                if (typeof window.wp !== 'undefined' && window.wp.data &&
                    window.wp.data.dispatch && window.wp.data.dispatch('core/editor')) {
                    try {
                        window.wp.data.dispatch('core/editor').editPost({ content: v });
                        touched = true;
                    } catch (err) { /* not a block-editor screen */ }
                }
            }

            return touched;
        },

        /**
 * Apply QA fix for a specific issue
 */
        markPartialComplete: function(e) {
            e.preventDefault();
            var $btn = $(this);
            if ($btn.prop('disabled')) {
                return; // the request of the first click is still on its way, or the mark is already off
            }
            $btn.prop('disabled', true);
            $btn.nextAll('.lf-partial-complete-error').remove();
            // The reason the server gave (a refusal of ajax_complete), or a general one (an expired nonce answers "-1"). Text, not markup.
            var failed = function(message) {
                var s = (langforgeAdmin && langforgeAdmin.strings) || {};
                $btn.after($('<span class="lf-partial-complete-error" role="alert" style="color:#b32d2e;margin-left:6px;"></span>').text(message || s.requestFailed || s.error || ''));
                $btn.prop('disabled', false);
            };
            $.post(langforgeAdmin.ajaxUrl, {
                action: 'langforge_partial_complete',
                nonce: langforgeAdmin.nonce,
                post_id: $btn.data('target')
            }, function(r) {
                if (r && r.success) {
                    // The mark is off: so goes the strip of the box (or the row of a stopped run) that showed it. The screen is not
                    // loaded again, the form of an edit screen keeps what was typed; the button stays disabled.
                    $btn.closest('.lf-partial-note, .lf-bulk-partial-list li').remove();
                    return;
                }
                failed(r && r.data && typeof r.data.message === 'string' ? r.data.message : '');
            }).fail(function(xhr) {
                var j = xhr && xhr.responseJSON;
                failed(j && j.data && typeof j.data.message === 'string' ? j.data.message : '');
            });
        },

        qaFix: function(e) {
            e.preventDefault();
            var $btn = $(this);
            var translationId = $btn.data('translation-id');
            var translationSegment = $btn.data('translation-segment');
            var suggestion = $btn.data('suggestion');

            $btn.prop('disabled', true).text((langforgeAdmin.strings && langforgeAdmin.strings.applying) || 'Applying...');

            $.ajax({
                url: langforgeAdmin.ajaxUrl,
                type: 'POST',
                data: {
                    action: 'langforge_qa_fix',
                    nonce: langforgeAdmin.nonce,
                    translation_id: translationId,
                    translation_segment: translationSegment,
                    suggestion: suggestion
                },
                success: function(r) {
                    if (r.success) {
 // server updated the DB; push the new value
                        // into whatever editor is on screen before flipping
                        // the badge to "Applied!". If we can't find a target
                        // input we offer a controlled reload so the user sees
                        // the real saved state, instead of a lying badge.
                        var applied = LF_Admin.syncPostEditFromServer(r.data || {});
                        var $issue = $btn.closest('.lf-qa-issue');
                        $btn.text(applied ? ((langforgeAdmin.strings && langforgeAdmin.strings.applied) || 'Applied!') : ((langforgeAdmin.strings && langforgeAdmin.strings.savedBadge) || 'Saved!')).css({background: '#059669'});
                        $issue.css({opacity: 0.5}).attr('data-applied', '1');
                        LF_Admin.toast((r.data && r.data.message) || (langforgeAdmin.strings && langforgeAdmin.strings.fixApplied) || 'Fix applied.');
                        if (!applied) {
                            $issue.find('.lf-qa-reload-hint').remove();
                            var reloadHtml = (langforgeAdmin.strings && langforgeAdmin.strings.changeSavedReload) || 'Change saved to translation. <a href="#" class="lf-qa-reload-link" style="color:#0EC49E;font-weight:600;">Refresh editor</a>';
                            $issue.append(
                                $('<p class="lf-qa-reload-hint" style="margin:6px 0 0;font-size:13px;color:#64748b;"></p>').html(reloadHtml)
                            );
                        }
                    } else {
                        $btn.prop('disabled', false).text((langforgeAdmin.strings && langforgeAdmin.strings.fix) || 'Fix');
                        LF_Admin.toast((r.data && r.data.message) || 'Fix failed.', 'error');
                    }
                },
                error: function() {
                    $btn.prop('disabled', false).text((langforgeAdmin.strings && langforgeAdmin.strings.fix) || 'Fix');
                    LF_Admin.toast((langforgeAdmin.strings && langforgeAdmin.strings.fixRequestFailed) || 'Fix request failed.', 'error');
                }
            });
        },

        unlinkTermTranslation: function(e) {
            e.preventDefault();

            if (!confirm((langforgeAdmin.strings && langforgeAdmin.strings.unlinkTermConfirm) || 'Unlink this term translation?')) {
                return;
            }

            var $btn = $(this);

            $.ajax({
                url: langforgeAdmin.ajaxUrl,
                type: 'POST',
                data: {
                    action: 'langforge_unlink_term_translation',
                    nonce: langforgeAdmin.nonce,
                    term_id: $btn.data('term-id'),
                    taxonomy: $btn.data('taxonomy'),
                    language: $btn.data('lang')
                },
                success: function(response) {
                    if (response.success) {
                        LF_Admin.toast(response.data.message || langforgeAdmin.strings.saved);
                        location.reload();
                    }
                }
            });
        }
    };

    $(document).ready(function() {
        LF_Admin.init();
    });

})(jQuery);
