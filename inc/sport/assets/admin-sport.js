/* ==========================================================================
   UNIVERSAL SPORT SOVIZZO - ADMIN JS (Editor Partita, Competizioni, Quick Edit)
   ========================================================================== */
jQuery(function($) {
	'use strict';

	var cfg = window.ussSportAdmin || {};

	/* ----------------------------------------------------------------------
	   1. EDITOR PARTITA (uss_match)
	   ---------------------------------------------------------------------- */
	if ($('#uss-match-details-box').length) {
		var $homeTeam   = $('#uss_home_team_id');
		var $awayTeam   = $('#uss_away_team_id');
		var $status     = $('#uss_match_status');
		var $roundLabel = $('#uss_round_label');
		var $titleInput = $('#title');

		function getSelectedTeamName($select, fallback) {
			var val = $select.val();
			if (!val || val === '0') {
				return fallback;
			}
			return $select.find('option:selected').text().trim();
		}

		function syncTeamLabels() {
			var hName = getSelectedTeamName($homeTeam, 'Squadra Casa');
			var aName = getSelectedTeamName($awayTeam, 'Squadra Ospite');
			$('.uss-label-home-team').text(hName);
			$('.uss-label-away-team').text(aName);
		}

		syncTeamLabels();
		$homeTeam.on('change', function() {
			syncTeamLabels();
			filterStaffList('home', $(this).val());
			runMatchValidator();
		});
		$awayTeam.on('change', function() {
			syncTeamLabels();
			filterStaffList('away', $(this).val());
			runMatchValidator();
		});

		// Pulsante "Genera titolo"
		$('#uss-generate-title-btn').on('click', function(e) {
			e.preventDefault();
			var hName = getSelectedTeamName($homeTeam, '');
			var aName = getSelectedTeamName($awayTeam, '');
			if (!hName || !aName) {
				window.alert('Seleziona prima sia la Squadra Casa sia la Squadra Ospite.');
				return;
			}
			var round = $.trim($roundLabel.val());
			var generated = round ? (round + ' — ' + hName + ' vs ' + aName) : (hName + ' vs ' + aName);
			$titleInput.val(generated).trigger('input').trigger('change');
			$('#title-prompt-text').addClass('screen-reader-text');
		});

		// Calcolo live totale dai parziali (1°T..4°T + eventuali TS)
		function recalcSideTotal(side) {
			var sum = 0;
			var hasAny = false;
			$('.uss-period-input[data-side="' + side + '"]').each(function() {
				var raw = $.trim($(this).val());
				if (raw !== '' && !isNaN(parseInt(raw, 10))) {
					sum += parseInt(raw, 10);
					hasAny = true;
				}
			});
			if (hasAny) {
				$('#uss_' + side + '_score').val(sum);
			}
			runMatchValidator();
		}

		$(document).on('input change', '.uss-period-input', function() {
			recalcSideTotal($(this).data('side'));
		});

		// Pulsanti rapidi 6-0 a tavolino
		$('.uss-forfeit-btn').on('click', function(e) {
			e.preventDefault();
			var winner = $(this).data('winner');
			$status.val('forfeit').trigger('change');
			$('.uss-period-input').val('');
			if (winner === 'home') {
				$('#uss_home_score').val(6);
				$('#uss_away_score').val(0);
			} else {
				$('#uss_home_score').val(0);
				$('#uss_away_score').val(6);
			}
			runMatchValidator();
		});

		// Costruzione riga distinta
		function buildRosterRowHtml(side, index, row) {
			var roles = cfg.roles || { 1: 'Ruolo 1', 2: 'Ruolo 2', 3: 'Ruolo 3', 4: 'Ruolo 4', 5: 'Ruolo 5' };
			var roleOptions = '<option value="0">—</option>';
			$.each(roles, function(rVal, rLabel) {
				var sel = (parseInt(row.role_group, 10) === parseInt(rVal, 10)) ? ' selected' : '';
				roleOptions += '<option value="' + rVal + '"' + sel + '>' + $('<div>').text(rLabel).html() + '</option>';
			});

			var pNameEsc = $('<div>').text(row.player_name || ('Giocatore #' + row.player_id)).html();
			var jerseyEsc = $('<div>').text(row.jersey_number || '').html();
			var playedChecked = (row.played === undefined || parseInt(row.played, 10) === 1) ? ' checked' : '';
			var capChecked = parseInt(row.is_captain, 10) === 1 ? ' checked' : '';
			var vcapChecked = parseInt(row.is_vice_captain, 10) === 1 ? ' checked' : '';
			var goalsVal = parseInt(row.goals, 10) || 0;
			var pensVal = parseInt(row.penalty_goals, 10) || 0;
			var prefix = 'uss_roster[' + side + '][' + index + ']';

			return (
				'<tr class="uss-roster-row" data-player-id="' + parseInt(row.player_id, 10) + '">' +
					'<td>' +
						'<input type="hidden" name="' + prefix + '[player_id]" value="' + parseInt(row.player_id, 10) + '">' +
						'<input type="checkbox" class="uss-played-cb" name="' + prefix + '[played]" value="1"' + playedChecked + ' title="Presente / Sceso in campo">' +
					'</td>' +
					'<td><input type="text" class="uss-jersey-input" name="' + prefix + '[jersey_number]" value="' + jerseyEsc + '" maxlength="10" placeholder="es. 51"></td>' +
					'<td class="col-player">' + pNameEsc + '</td>' +
					'<td><select class="uss-role-select" name="' + prefix + '[role_group]">' + roleOptions + '</select></td>' +
					'<td><input type="number" class="uss-goals-input" name="' + prefix + '[goals]" value="' + goalsVal + '" min="0" max="99"></td>' +
					'<td><input type="number" class="uss-pens-input" name="' + prefix + '[penalty_goals]" value="' + pensVal + '" min="0" max="99"></td>' +
					'<td><input type="checkbox" class="uss-cap-cb" name="' + prefix + '[is_captain]" value="1"' + capChecked + ' title="Capitano (K)"></td>' +
					'<td><input type="checkbox" class="uss-vcap-cb" name="' + prefix + '[is_vice_captain]" value="1"' + vcapChecked + ' title="Vicecapitano (VK)"></td>' +
					'<td><button type="button" class="button uss-btn-remove-row" title="Rimuovi dalla distinta">&times;</button></td>' +
				'</tr>'
			);
		}

		function nextRosterIndex(side) {
			var $tbody = $('#uss-roster-tbody-' + side);
			var maxIdx = parseInt($tbody.attr('data-next-index'), 10);
			if (isNaN(maxIdx)) {
				maxIdx = $tbody.find('tr.uss-roster-row').length;
			}
			$tbody.attr('data-next-index', maxIdx + 1);
			return maxIdx;
		}

		function hasPlayerInSide(side, playerId) {
			return $('#uss-roster-tbody-' + side + ' tr.uss-roster-row[data-player-id="' + parseInt(playerId, 10) + '"]').length > 0;
		}

		// Pulsante AJAX "Carica rosa squadra"
		$('.uss-load-roster-btn').on('click', function(e) {
			e.preventDefault();
			var $btn = $(this);
			var side = $btn.data('side');
			var teamId = (side === 'home') ? $homeTeam.val() : $awayTeam.val();

			if (!teamId || teamId === '0') {
				window.alert('Seleziona prima la squadra nel box Dati Gara.');
				return;
			}

			$btn.prop('disabled', true).text('Caricamento...');

			$.post(cfg.ajaxUrl, {
				action: 'uss_sport_load_team_roster',
				nonce: cfg.nonce,
				team_id: teamId
			}).done(function(resp) {
				if (!resp || !resp.success) {
					window.alert((resp && resp.data && resp.data.message) ? resp.data.message : 'Errore durante il caricamento della rosa.');
					return;
				}
				var players = resp.data.players || [];
				var $tbody = $('#uss-roster-tbody-' + side);
				var added = 0;

				if (players.length === 0) {
					window.alert('Nessun giocatore trovato assegnato a questa squadra.');
				} else {
					$tbody.find('tr.uss-roster-empty').remove();
					$.each(players, function(_, p) {
						if (!hasPlayerInSide(side, p.id)) {
							var idx = nextRosterIndex(side);
							$tbody.append(buildRosterRowHtml(side, idx, {
								player_id: p.id,
								player_name: p.name,
								jersey_number: p.default_number || '',
								role_group: p.role || 0,
								played: 1,
								goals: 0,
								penalty_goals: 0,
								is_captain: 0,
								is_vice_captain: 0
							}));
							added++;
						}
					});
					if (added === 0) {
						window.alert('Tutti i giocatori di questa squadra sono già presenti in distinta.');
					}
				}

				filterStaffList(side, teamId);
				runMatchValidator();
			}).fail(function() {
				window.alert('Errore di rete durante il caricamento della rosa.');
			}).always(function() {
				$btn.prop('disabled', false).text('Carica rosa squadra');
			});
		});

		// Aggiungi singolo giocatore alla distinta
		$('.uss-add-single-player-btn').on('click', function(e) {
			e.preventDefault();
			var side = $(this).data('side');
			var $sel = $('#uss-add-player-select-' + side);
			var pid = parseInt($sel.val(), 10);
			if (!pid) {
				return;
			}
			if (hasPlayerInSide(side, pid)) {
				window.alert('Questo giocatore è già presente in distinta.');
				return;
			}
			var $opt = $sel.find('option:selected');
			var $tbody = $('#uss-roster-tbody-' + side);
			$tbody.find('tr.uss-roster-empty').remove();
			var idx = nextRosterIndex(side);
			$tbody.append(buildRosterRowHtml(side, idx, {
				player_id: pid,
				player_name: $opt.data('name') || $opt.text(),
				jersey_number: $opt.data('number') || '',
				role_group: $opt.data('role') || 0,
				played: 1,
				goals: 0,
				penalty_goals: 0,
				is_captain: 0,
				is_vice_captain: 0
			}));
			$sel.val('');
			runMatchValidator();
		});

		// Ordina distinta per Ruolo (5 -> 1) e Numero maglia
		$('.uss-sort-roster-btn').on('click', function(e) {
			e.preventDefault();
			var side = $(this).data('side');
			var $tbody = $('#uss-roster-tbody-' + side);
			var rows = $tbody.find('tr.uss-roster-row').get();
			rows.sort(function(a, b) {
				var rA = parseInt($(a).find('.uss-role-select').val(), 10) || 0;
				var rB = parseInt($(b).find('.uss-role-select').val(), 10) || 0;
				if (rB !== rA) {
					return rB - rA;
				}
				var nA = parseInt($(a).find('.uss-jersey-input').val(), 10) || 999;
				var nB = parseInt($(b).find('.uss-jersey-input').val(), 10) || 999;
				return nA - nB;
			});
			$.each(rows, function(_, r) {
				$tbody.append(r);
			});
		});

		// Rimuovi riga distinta
		$(document).on('click', '.uss-roster-panel .uss-btn-remove-row', function(e) {
			e.preventDefault();
			var $tbody = $(this).closest('tbody');
			$(this).closest('tr').remove();
			if ($tbody.find('tr.uss-roster-row').length === 0) {
				$tbody.html('<tr class="uss-roster-empty"><td colspan="9"><em>Nessun giocatore in distinta. Usa "Carica rosa squadra" o aggiungi un giocatore.</em></td></tr>');
			}
			runMatchValidator();
		});

		// Esclusione reciproca K / VK e auto-deduzione ruolo da prima cifra maglia se ruolo è 0
		$(document).on('change', '.uss-cap-cb', function() {
			if ($(this).is(':checked')) {
				$(this).closest('tr').find('.uss-vcap-cb').prop('checked', false);
			}
		});
		$(document).on('change', '.uss-vcap-cb', function() {
			if ($(this).is(':checked')) {
				$(this).closest('tr').find('.uss-cap-cb').prop('checked', false);
			}
		});
		$(document).on('input change', '.uss-jersey-input', function() {
			var val = $.trim($(this).val()).replace(/[^0-9]/g, '');
			var $roleSel = $(this).closest('tr').find('.uss-role-select');
			if (val.length >= 1 && $roleSel.val() === '0') {
				var first = parseInt(val.charAt(0), 10);
				if (first >= 1 && first <= 5) {
					$roleSel.val(String(first));
				}
			}
			runMatchValidator();
		});

		$(document).on('input change', '#uss_home_score, #uss_away_score, #uss_own_goals_home, #uss_own_goals_away, #uss_match_status, .uss-played-cb, .uss-role-select, .uss-goals-input, .uss-pens-input, #uss_ot1_home, #uss_ot1_away, #uss_ot2_home, #uss_ot2_away, #uss_decided_by', function() {
			runMatchValidator();
		});

		// Filtro visivo Staff Tecnico per squadra (mantiene sempre visibili quelli già selezionati)
		function filterStaffList(side, teamId) {
			var $panel = $('.uss-staff-panel[data-side="' + side + '"]');
			var showAll = $panel.find('.uss-staff-show-all').is(':checked');
			var tidStr = String(parseInt(teamId, 10) || 0);

			$panel.find('.uss-staff-item').each(function() {
				var $item = $(this);
				var isChecked = $item.find('input[type="checkbox"]').is(':checked');
				var itemTeams = String($item.attr('data-teams') || '').split(',');
				var matches = (tidStr !== '0' && $.inArray(tidStr, itemTeams) !== -1);
				if (showAll || isChecked || matches || tidStr === '0') {
					$item.show();
				} else {
					$item.hide();
				}
			});
		}

		$('.uss-staff-show-all').on('change', function() {
			var side = $(this).closest('.uss-staff-panel').data('side');
			var tid = (side === 'home') ? $homeTeam.val() : $awayTeam.val();
			filterStaffList(side, tid);
		});

		filterStaffList('home', $homeTeam.val());
		filterStaffList('away', $awayTeam.val());

		// Validatore Live NON Bloccante (Regola 1 convocati 6-12, quadratura gol, Regola 8, coerenza maglia/ruolo)
		function runMatchValidator() {
			var $box = $('#uss-match-validator');
			var $list = $('#uss-match-validator-list');
			if (!$box.length) {
				return;
			}

			var items = [];
			var hasWarn = false;
			var status = $status.val();
			var decidedBy = $('#uss_decided_by').val();
			var hasOt = ($.trim($('#uss_ot1_home').val()) !== '' || $.trim($('#uss_ot1_away').val()) !== '' || $.trim($('#uss_ot2_home').val()) !== '' || $.trim($('#uss_ot2_away').val()) !== '' || decidedBy === 'ot' || decidedBy === 'pens');

			if ($homeTeam.val() && $homeTeam.val() !== '0' && $homeTeam.val() === $awayTeam.val()) {
				hasWarn = true;
				items.push({ type: 'warn', text: 'Squadra Casa e Squadra Ospite coincidono.' });
			}

			var sides = [
				{ key: 'home', label: getSelectedTeamName($homeTeam, 'Casa') },
				{ key: 'away', label: getSelectedTeamName($awayTeam, 'Ospite') }
			];

			$.each(sides, function(_, s) {
				var $rows = $('#uss-roster-tbody-' + s.key + ' tr.uss-roster-row');
				var presentCount = 0;
				var goalSum = 0;
				var jerseyMismatch = 0;
				var rule8Exceed = 0;

				$rows.each(function() {
					var $r = $(this);
					var isPlayed = $r.find('.uss-played-cb').is(':checked');
					if (isPlayed) {
						presentCount++;
					}
					var g = parseInt($r.find('.uss-goals-input').val(), 10) || 0;
					var p = parseInt($r.find('.uss-pens-input').val(), 10) || 0;
					goalSum += g;

					if (!hasOt && (g - p) > 12) {
						rule8Exceed++;
					}

					var jerseyDigits = $.trim($r.find('.uss-jersey-input').val()).replace(/[^0-9]/g, '');
					var roleVal = parseInt($r.find('.uss-role-select').val(), 10) || 0;
					if (jerseyDigits.length >= 2 && roleVal >= 1 && roleVal <= 5) {
						var first = parseInt(jerseyDigits.charAt(0), 10);
						if (first >= 1 && first <= 5 && first !== roleVal) {
							jerseyMismatch++;
						}
					}
				});

				// Aggiorna badge conteggio sul pannello distinta
				var $badge = $('#uss-roster-count-' + s.key);
				$badge.text(presentCount + ' presenti').removeClass('is-ok is-warn');
				if (presentCount > 0) {
					if (presentCount >= 6 && presentCount <= 12) {
						$badge.addClass('is-ok');
					} else {
						$badge.addClass('is-warn');
					}
				}

				if (presentCount > 0 && (presentCount < 6 || presentCount > 12)) {
					hasWarn = true;
					items.push({ type: 'warn', text: s.label + ': ' + presentCount + ' convocati presenti (Regola 1 prevede da 6 a 12 giocatori a referto).' });
				}

				var scoreRaw = $.trim($('#uss_' + s.key + '_score').val());
				var ownGoals = parseInt($('#uss_own_goals_' + s.key).val(), 10) || 0;
				if (status === 'played' && scoreRaw !== '' && $rows.length > 0) {
					var scoreNum = parseInt(scoreRaw, 10);
					if ((goalSum + ownGoals) !== scoreNum) {
						hasWarn = true;
						items.push({
							type: 'warn',
							text: s.label + ': somma gol distinta (' + goalSum + ')' + (ownGoals > 0 ? ' + autogol (' + ownGoals + ')' : '') + ' ≠ punteggio finale (' + scoreNum + ').'
						});
					} else {
						items.push({
							type: 'ok',
							text: s.label + ': distinta OK (' + presentCount + ' presenti, gol quadrati ' + scoreNum + '/' + scoreNum + ').'
						});
					}
				}

				if (status === 'forfeit' && goalSum > 0) {
					hasWarn = true;
					items.push({ type: 'warn', text: s.label + ': partita a tavolino con gol individuali inseriti (non verranno conteggiati nei marcatori).' });
				}

				if (rule8Exceed > 0) {
					hasWarn = true;
					items.push({ type: 'warn', text: s.label + ': ' + rule8Exceed + ' giocatore/i con più di 12 gol su azione (verifica Regola 8 o indica eventuali gol su rigore).' });
				}

				if (jerseyMismatch > 0) {
					hasWarn = true;
					items.push({ type: 'warn', text: s.label + ': ' + jerseyMismatch + ' giocatore/i con prima cifra maglia diversa dal Ruolo selezionato.' });
				}
			});

			if (items.length === 0) {
				items.push({ type: 'ok', text: 'Nessuna anomalia rilevata. Puoi salvare la partita in qualsiasi momento (anche come bozza parziale).' });
			}

			$list.empty();
			$.each(items, function(_, it) {
				$list.append('<li class="v-' + it.type + '">' + $('<div>').text(it.text).html() + '</li>');
			});

			$box.removeClass('is-ok is-warn').addClass(hasWarn ? 'is-warn' : 'is-ok');
		}

		runMatchValidator();
	}

	/* ----------------------------------------------------------------------
	   2. COMPETIZIONI (uss_competition): Classifica Manuale, Rettifiche & Quick Edit
	   ---------------------------------------------------------------------- */
	var $standingsMode = $('#comp_standings_mode');
	if ($standingsMode.length) {
		function toggleManualStandingsBox() {
			var isManual = ($standingsMode.val() === 'manual');
			$('#uss-manual-standings-row').toggle(isManual);
		}
		toggleManualStandingsBox();
		$standingsMode.on('change', toggleManualStandingsBox);
	}

	function buildTeamOptionsHtml(selectedId) {
		var teams = cfg.teams || [];
		var html = '<option value="0">— Seleziona squadra —</option>';
		$.each(teams, function(_, t) {
			var sel = (parseInt(selectedId, 10) === parseInt(t.id, 10)) ? ' selected' : '';
			html += '<option value="' + t.id + '"' + sel + '>' + $('<div>').text(t.name).html() + '</option>';
		});
		return html;
	}

	// Repeater Penalizzazioni / Rettifiche
	$('#uss-add-adj-row').on('click', function(e) {
		e.preventDefault();
		var $tbody = $('#uss-adj-tbody');
		var idx = parseInt($tbody.attr('data-next-index'), 10) || $tbody.find('tr').length;
		$tbody.attr('data-next-index', idx + 1);
		$tbody.find('tr.uss-empty-row').remove();
		$tbody.append(
			'<tr>' +
				'<td><select name="comp_adjustments[' + idx + '][team_id]">' + buildTeamOptionsHtml(0) + '</select></td>' +
				'<td><input type="number" name="comp_adjustments[' + idx + '][pts_adj]" value="0" step="1"></td>' +
				'<td><input type="text" name="comp_adjustments[' + idx + '][note]" value="" class="regular-text" placeholder="es. Penalizzazione disciplinare"></td>' +
				'<td><button type="button" class="button uss-btn-remove-row">&times;</button></td>' +
			'</tr>'
		);
	});

	// Repeater Classifica Manuale
	$('#uss-add-manual-row').on('click', function(e) {
		e.preventDefault();
		var $tbody = $('#uss-manual-standings-tbody');
		var idx = parseInt($tbody.attr('data-next-index'), 10) || $tbody.find('tr').length;
		$tbody.attr('data-next-index', idx + 1);
		$tbody.find('tr.uss-empty-row').remove();
		$tbody.append(
			'<tr class="uss-manual-row">' +
				'<td><select name="comp_manual_standings[' + idx + '][team_id]">' + buildTeamOptionsHtml(0) + '</select></td>' +
				'<td><input type="number" class="m-p" name="comp_manual_standings[' + idx + '][p]" value="0" min="0"></td>' +
				'<td><input type="number" class="m-w" name="comp_manual_standings[' + idx + '][w]" value="0" min="0"></td>' +
				'<td><input type="number" class="m-d" name="comp_manual_standings[' + idx + '][d]" value="0" min="0"></td>' +
				'<td><input type="number" class="m-l" name="comp_manual_standings[' + idx + '][l]" value="0" min="0"></td>' +
				'<td><input type="number" class="m-gf" name="comp_manual_standings[' + idx + '][gf]" value="0" min="0"></td>' +
				'<td><input type="number" class="m-gs" name="comp_manual_standings[' + idx + '][gs]" value="0" min="0"></td>' +
				'<td class="m-gd">0</td>' +
				'<td><input type="number" class="m-pts" name="comp_manual_standings[' + idx + '][pts]" value="0"></td>' +
				'<td><button type="button" class="button uss-btn-remove-row">&times;</button></td>' +
			'</tr>'
		);
	});

	$(document).on('input change', '.uss-manual-row .m-gf, .uss-manual-row .m-gs', function() {
		var $tr = $(this).closest('tr');
		var gf = parseInt($tr.find('.m-gf').val(), 10) || 0;
		var gs = parseInt($tr.find('.m-gs').val(), 10) || 0;
		var gd = gf - gs;
		$tr.find('.m-gd').text((gd > 0 ? '+' : '') + gd);
	});

	$('#uss-calc-manual-pts').on('click', function(e) {
		e.preventDefault();
		$('#uss-manual-standings-tbody tr.uss-manual-row').each(function() {
			var $tr = $(this);
			var w = parseInt($tr.find('.m-w').val(), 10) || 0;
			var d = parseInt($tr.find('.m-d').val(), 10) || 0;
			var l = parseInt($tr.find('.m-l').val(), 10) || 0;
			var gf = parseInt($tr.find('.m-gf').val(), 10) || 0;
			var gs = parseInt($tr.find('.m-gs').val(), 10) || 0;
			$tr.find('.m-p').val(w + d + l);
			$tr.find('.m-pts').val((w * 3) + d);
			var gd = gf - gs;
			$tr.find('.m-gd').text((gd > 0 ? '+' : '') + gd);
		});
	});

	$(document).on('click', '.uss-comp-repeater-table .uss-btn-remove-row', function(e) {
		e.preventDefault();
		$(this).closest('tr').remove();
	});

	// Quick Edit Competizioni (uss_competition)
	if ($('body.taxonomy-uss_competition').length) {
		$('#the-list').on('click', '.editinline', function() {
			var $row = $(this).closest('tr');
			var termId = ($row.attr('id') || '').replace('tag-', '');
			var statusVal = $row.find('.uss-comp-status-val').attr('data-val');
			var hiddenVal = $row.find('.uss-comp-vis-val').attr('data-val');

			setTimeout(function() {
				var $editRow = $('#edit-' + termId);
				if (statusVal) {
					$editRow.find('.uss-qe-comp-status').val(statusVal);
				}
				$editRow.find('.uss-qe-comp-hidden').prop('checked', hiddenVal === '1');
			}, 50);
		});
	}

	// Quick Edit Giocatori (uss_player)
	if ($('body.post-type-uss_player').length && typeof inlineEditPost !== 'undefined') {
		var origEdit = inlineEditPost.edit;
		inlineEditPost.edit = function(id) {
			origEdit.apply(this, arguments);
			var postId = 0;
			if (typeof id === 'object') {
				postId = parseInt(this.getId(id), 10);
			} else {
				postId = parseInt(id, 10);
			}
			if (postId > 0) {
				var $postRow = $('#post-' + postId);
				var roleVal = $postRow.find('.uss-player-role-val').attr('data-val') || '0';
				$('#edit-' + postId).find('.uss-qe-player-role').val(roleVal);
			}
		};
	}
});
