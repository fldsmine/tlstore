import 'package:cached_network_image/cached_network_image.dart';
import 'package:flutter/material.dart';
import 'package:go_router/go_router.dart';

import '../../../../services/auth_api.dart';
import '../../../../services/media_url.dart';
import '../../../../widgets/auth_components.dart';

/// Everything the member has done on sponsored tasks.
///
/// The dashboard strip only shows today's untouched tasks, so a task disappeared
/// the moment it was opened — even when the proof was never uploaded. This page
/// is the other half of that story: the tasks whose proof is still owed (with a
/// way back into the task to finish them), the proofs waiting for a verdict, and
/// the decided ones with their reason, their timeline and what was paid.
///
/// Every card opens a sheet with the full record, because the useful question is
/// almost always "why?" — which a one-line status cannot answer.
class MySponsoredTasksScreen extends StatefulWidget {
  const MySponsoredTasksScreen({
    super.key,
    required this.api,
    required this.token,
    this.user = const {},
  });

  final AuthApi api;
  final String token;
  final Map<String, dynamic> user;

  @override
  State<MySponsoredTasksScreen> createState() => _MySponsoredTasksScreenState();
}

class _MySponsoredTasksScreenState extends State<MySponsoredTasksScreen> {
  List<Map<String, dynamic>> _rows = const [];
  Map<String, int> _counts = const {};
  bool _enabled = true;
  bool _loading = true;
  bool _loadingMore = false;
  String? _error;
  int _page = 1;
  int _lastPage = 1;
  String _filter = 'All';

  @override
  void initState() {
    super.initState();
    _load(reset: true);
  }

  Map<String, dynamic>? _map(dynamic value) =>
      value is Map ? Map<String, dynamic>.from(value) : null;

  Future<void> _load({bool reset = false, bool more = false}) async {
    if (reset) {
      setState(() {
        _loading = true;
        _error = null;
        _page = 1;
      });
    } else if (more) {
      setState(() => _loadingMore = true);
    }

    final target = more ? _page + 1 : 1;

    try {
      final response = await widget.api.sponsoredTaskSubmissions(
        widget.token,
        page: target,
      );
      final raw = response['data'];
      final rows = raw is List
          ? raw
                .whereType<Map>()
                .map(_map)
                .whereType<Map<String, dynamic>>()
                .toList()
          : <Map<String, dynamic>>[];
      final meta = _map(response['meta']) ?? const <String, dynamic>{};
      final counts = _map(meta['counts']) ?? const <String, dynamic>{};
      final lastPage = meta['last_page'];

      if (!mounted) return;

      setState(() {
        _enabled = response['enabled'] != false;
        _counts = {
          'awaiting_proof': _intOf(counts['awaiting_proof']),
          'pending': _intOf(counts['pending']),
          'approved': _intOf(counts['approved']),
          'rejected': _intOf(counts['rejected']),
        };
        // Page 1 is the newest, so "load older" appends behind what is shown.
        _rows = more ? [..._rows, ...rows] : rows;
        _page = target;
        _lastPage = lastPage is num ? lastPage.toInt() : 1;
        _loading = false;
        _loadingMore = false;
      });
    } on AuthException catch (error) {
      if (!mounted) return;
      setState(() {
        _loading = false;
        _loadingMore = false;
        _error = error.message;
      });
    }
  }

  static int _intOf(dynamic value) => value is num ? value.toInt() : 0;

  /// One row's task payload, which is the same shape the feed hands the strip.
  Map<String, dynamic>? _taskOf(Map<String, dynamic> row) => _map(row['task']);

  String _statusOf(Map<String, dynamic> row) =>
      (row['status'] ?? 'opened').toString();

  bool _matches(String filter, Map<String, dynamic> row) {
    final status = _statusOf(row);
    return switch (filter) {
      'Proof needed' => status == 'opened',
      'In review' => status == 'pending',
      'Completed' => status == 'approved' || status == 'rejected',
      _ => true,
    };
  }

  /// The list is grouped so the member always sees what still needs them first.
  List<(String, String, List<Map<String, dynamic>>)> _sections(
    List<Map<String, dynamic>> rows,
  ) {
    if (_filter != 'All') {
      return [('', '', rows)];
    }

    final awaiting = rows.where((row) => _statusOf(row) == 'opened').toList();
    final pending = rows.where((row) => _statusOf(row) == 'pending').toList();
    final decided = rows
        .where((row) => const {'approved', 'rejected'}.contains(_statusOf(row)))
        .toList();

    return [
      (
        'Still to finish',
        'Opened, but no proof uploaded yet.',
        awaiting,
      ),
      ('Waiting for a decision', 'Your proof is being checked.', pending),
      ('Decided', 'Paid or closed, with the reason.', decided),
    ];
  }

  /// Opens the task itself, which is where a proof is uploaded. The task page
  /// refreshes the row it was given, so the list is reloaded on the way back.
  Future<void> _openTask(Map<String, dynamic> row) async {
    final task = _taskOf(row);
    final id = task?['id'];
    if (task == null || id == null) return;

    await context.push<Object?>('/sponsored-tasks/$id', extra: task);
    if (mounted) await _load(reset: true);
  }

  Future<void> _showDetails(Map<String, dynamic> row) async {
    final action = await showModalBottomSheet<String>(
      context: context,
      isScrollControlled: true,
      useSafeArea: true,
      backgroundColor: Colors.white,
      shape: const RoundedRectangleBorder(
        borderRadius: BorderRadius.vertical(top: Radius.circular(22)),
      ),
      builder: (sheetContext) => _SubmissionSheet(row: row),
    );

    if (!mounted || action == null) return;
    if (action == 'complete' || action == 'open') {
      await _openTask(row);
    }
  }

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);
    final colors = theme.colorScheme;
    final visible = _rows.where((row) => _matches(_filter, row)).toList();
    final sections = _sections(visible);

    return Scaffold(
      appBar: AppBar(title: const Text('My sponsored tasks')),
      body: RefreshIndicator(
        onRefresh: () => _load(reset: true),
        child: ListView(
          padding: const EdgeInsets.fromLTRB(18, 12, 18, 28),
          children: [
            _SummaryCard(counts: _counts, enabled: _enabled),
            const SizedBox(height: 14),
            _FilterBar(
              filter: _filter,
              counts: _counts,
              onChanged: (value) => setState(() => _filter = value),
            ),
            if (_loading)
              const Padding(
                padding: EdgeInsets.symmetric(vertical: 48),
                child: Center(
                  child: CircularProgressIndicator(color: brandGreen),
                ),
              )
            else if (_error != null && _rows.isEmpty)
              _ErrorState(message: _error!, onRetry: () => _load(reset: true))
            else if (visible.isEmpty)
              _EmptyState(
                filtered: _rows.isNotEmpty,
                onBrowse: () => Navigator.of(context).maybePop(),
              )
            else
              for (final (title, subtitle, rows) in sections) ...[
                if (rows.isEmpty) const SizedBox.shrink()
                else ...[
                  if (title.isNotEmpty) ...[
                    const SizedBox(height: 20),
                    _SectionHeader(
                      title: title,
                      subtitle: subtitle,
                      count: rows.length,
                    ),
                  ],
                  for (final row in rows)
                    Padding(
                      padding: const EdgeInsets.only(top: 10),
                      child: _SubmissionCard(
                        row: row,
                        onTap: () => _showDetails(row),
                        onComplete: () => _openTask(row),
                      ),
                    ),
                ],
              ],
            if (_loadingMore)
              const Padding(
                padding: EdgeInsets.all(18),
                child: Center(
                  child: CircularProgressIndicator(color: brandGreen),
                ),
              )
            else if (!_loading && _page < _lastPage && visible.isNotEmpty)
              Padding(
                padding: const EdgeInsets.only(top: 16),
                child: OutlinedButton.icon(
                  onPressed: () => _load(more: true),
                  icon: const Icon(Icons.expand_more_rounded),
                  label: const Text('Load older tasks'),
                ),
              ),
            const SizedBox(height: 8),
            Text(
              'Each sponsored task can be done once. A proof is accepted only '
              'while the task is still live on the day it was published.',
              textAlign: TextAlign.center,
              style: theme.textTheme.bodySmall?.copyWith(
                color: colors.onSurfaceVariant,
                height: 1.45,
              ),
            ),
          ],
        ),
      ),
    );
  }
}

/// The three numbers that answer "where do I stand?" before scrolling.
class _SummaryCard extends StatelessWidget {
  const _SummaryCard({required this.counts, required this.enabled});

  final Map<String, int> counts;
  final bool enabled;

  @override
  Widget build(BuildContext context) {
    final approved = counts['approved'] ?? 0;
    final rejected = counts['rejected'] ?? 0;
    final settled = approved + rejected;

    return Container(
      padding: const EdgeInsets.fromLTRB(18, 18, 18, 16),
      decoration: BoxDecoration(
        gradient: const LinearGradient(
          begin: Alignment.topLeft,
          end: Alignment.bottomRight,
          colors: [Color(0xFF17694A), brandGreen],
        ),
        borderRadius: BorderRadius.circular(18),
      ),
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          Row(
            children: [
              const Icon(
                Icons.campaign_rounded,
                color: Colors.white,
                size: 20,
              ),
              const SizedBox(width: 8),
              const Expanded(
                child: Text(
                  'Sponsored tasks',
                  style: TextStyle(
                    color: Colors.white,
                    fontSize: 15,
                    fontWeight: FontWeight.w800,
                  ),
                ),
              ),
              Container(
                padding: const EdgeInsets.symmetric(
                  horizontal: 9,
                  vertical: 4,
                ),
                decoration: BoxDecoration(
                  color: Colors.white.withValues(alpha: .18),
                  borderRadius: BorderRadius.circular(20),
                ),
                child: Text(
                  settled == 1 ? '1 decided' : '$settled decided',
                  style: const TextStyle(
                    color: Colors.white,
                    fontSize: 11,
                    fontWeight: FontWeight.w700,
                  ),
                ),
              ),
            ],
          ),
          const SizedBox(height: 14),
          Row(
            children: [
              Expanded(
                child: _SummaryTile(
                  label: 'Proof owed',
                  value: counts['awaiting_proof'] ?? 0,
                  icon: Icons.upload_file_rounded,
                ),
              ),
              const SizedBox(width: 10),
              Expanded(
                child: _SummaryTile(
                  label: 'In review',
                  value: counts['pending'] ?? 0,
                  icon: Icons.hourglass_top_rounded,
                ),
              ),
              const SizedBox(width: 10),
              Expanded(
                child: _SummaryTile(
                  label: 'Approved',
                  value: approved,
                  icon: Icons.verified_rounded,
                ),
              ),
            ],
          ),
          if (!enabled) ...[
            const SizedBox(height: 14),
            Container(
              padding: const EdgeInsets.all(11),
              decoration: BoxDecoration(
                color: Colors.white.withValues(alpha: .14),
                borderRadius: BorderRadius.circular(12),
              ),
              child: const Row(
                children: [
                  Icon(
                    Icons.info_outline_rounded,
                    color: Colors.white,
                    size: 16,
                  ),
                  SizedBox(width: 8),
                  Expanded(
                    child: Text(
                      'New sponsored tasks are paused right now. Your history '
                      'is still here.',
                      style: TextStyle(
                        color: Colors.white,
                        fontSize: 11.5,
                        height: 1.4,
                      ),
                    ),
                  ),
                ],
              ),
            ),
          ],
        ],
      ),
    );
  }
}

class _SummaryTile extends StatelessWidget {
  const _SummaryTile({
    required this.label,
    required this.value,
    required this.icon,
  });

  final String label;
  final int value;
  final IconData icon;

  @override
  Widget build(BuildContext context) {
    return Container(
      padding: const EdgeInsets.symmetric(horizontal: 10, vertical: 11),
      decoration: BoxDecoration(
        color: Colors.white.withValues(alpha: .14),
        borderRadius: BorderRadius.circular(12),
      ),
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          Icon(icon, color: Colors.white.withValues(alpha: .85), size: 15),
          const SizedBox(height: 6),
          Text(
            '$value',
            style: const TextStyle(
              color: Colors.white,
              fontSize: 19,
              fontWeight: FontWeight.w800,
              height: 1.1,
            ),
          ),
          const SizedBox(height: 2),
          Text(
            label,
            maxLines: 1,
            overflow: TextOverflow.ellipsis,
            style: TextStyle(
              color: Colors.white.withValues(alpha: .82),
              fontSize: 10.5,
              fontWeight: FontWeight.w600,
            ),
          ),
        ],
      ),
    );
  }
}

class _FilterBar extends StatelessWidget {
  const _FilterBar({
    required this.filter,
    required this.counts,
    required this.onChanged,
  });

  final String filter;
  final Map<String, int> counts;
  final ValueChanged<String> onChanged;

  @override
  Widget build(BuildContext context) {
    final awaitingProof = counts['awaiting_proof'] ?? 0;
    final pending = counts['pending'] ?? 0;
    final approved = counts['approved'] ?? 0;
    final rejected = counts['rejected'] ?? 0;

    final options = <(String, int)>[
      ('All', awaitingProof + pending + approved + rejected),
      ('Proof needed', awaitingProof),
      ('In review', pending),
      ('Completed', approved + rejected),
    ];

    return SingleChildScrollView(
      scrollDirection: Axis.horizontal,
      child: Row(
        children: [
          for (final (label, count) in options)
            Padding(
              padding: const EdgeInsets.only(right: 8),
              child: ChoiceChip(
                label: Text(count > 0 ? '$label · $count' : label),
                selected: filter == label,
                onSelected: (_) => onChanged(label),
              ),
            ),
        ],
      ),
    );
  }
}

class _SectionHeader extends StatelessWidget {
  const _SectionHeader({
    required this.title,
    required this.subtitle,
    required this.count,
  });

  final String title;
  final String subtitle;
  final int count;

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);
    return Row(
      crossAxisAlignment: CrossAxisAlignment.start,
      children: [
        Expanded(
          child: Column(
            crossAxisAlignment: CrossAxisAlignment.start,
            children: [
              Text(
                title,
                style: theme.textTheme.titleSmall?.copyWith(
                  fontWeight: FontWeight.w800,
                  color: ink,
                ),
              ),
              if (subtitle.isNotEmpty) ...[
                const SizedBox(height: 2),
                Text(
                  subtitle,
                  style: theme.textTheme.bodySmall?.copyWith(color: mutedInk),
                ),
              ],
            ],
          ),
        ),
        Padding(
          padding: const EdgeInsets.only(top: 1),
          child: Container(
            padding: const EdgeInsets.symmetric(horizontal: 8, vertical: 3),
            decoration: BoxDecoration(
              color: const Color(0xFFF1F4F0),
              borderRadius: BorderRadius.circular(20),
            ),
            child: Text(
              '$count',
              style: const TextStyle(
                fontSize: 11,
                fontWeight: FontWeight.w700,
                color: mutedInk,
              ),
            ),
          ),
        ),
      ],
    );
  }
}

/// One submission in the list: the task, where it stands, and the one action
/// that is still possible.
class _SubmissionCard extends StatelessWidget {
  const _SubmissionCard({
    required this.row,
    required this.onTap,
    required this.onComplete,
  });

  final Map<String, dynamic> row;
  final VoidCallback onTap;
  final VoidCallback onComplete;

  Map<String, dynamic>? get _task {
    final task = row['task'];
    return task is Map ? Map<String, dynamic>.from(task) : null;
  }

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);
    final task = _task;
    final status = (row['status'] ?? 'opened').toString();
    final approved = status == 'approved';
    final rejected = status == 'rejected';
    final awaitingProof = status == 'opened';
    final canSubmit = row['can_submit_proof'] == true;
    final reason = (row['decision_reason'] ?? '').toString().trim();
    final awarded = (row['awarded_label'] ?? '').toString().trim();

    return Material(
      color: Colors.white,
      borderRadius: BorderRadius.circular(16),
      child: InkWell(
        onTap: onTap,
        borderRadius: BorderRadius.circular(16),
        child: Container(
          padding: const EdgeInsets.all(13),
          decoration: BoxDecoration(
            borderRadius: BorderRadius.circular(16),
            border: Border.all(color: const Color(0xFFE6EAE5)),
          ),
          child: Column(
            crossAxisAlignment: CrossAxisAlignment.start,
            children: [
              Row(
                crossAxisAlignment: CrossAxisAlignment.start,
                children: [
                  _TaskThumbnail(task: task),
                  const SizedBox(width: 12),
                  Expanded(
                    child: Column(
                      crossAxisAlignment: CrossAxisAlignment.start,
                      children: [
                        Text(
                          (task?['title'] ?? 'Sponsored task').toString(),
                          maxLines: 2,
                          overflow: TextOverflow.ellipsis,
                          style: const TextStyle(
                            fontSize: 13.5,
                            height: 1.3,
                            fontWeight: FontWeight.w800,
                            color: ink,
                          ),
                        ),
                        const SizedBox(height: 4),
                        Text(
                          _metaLine(row),
                          maxLines: 1,
                          overflow: TextOverflow.ellipsis,
                          style: const TextStyle(
                            fontSize: 11,
                            color: mutedInk,
                            fontWeight: FontWeight.w600,
                          ),
                        ),
                        const SizedBox(height: 7),
                        _StatusPill(row: row),
                      ],
                    ),
                  ),
                  const SizedBox(width: 6),
                  const Padding(
                    padding: EdgeInsets.only(top: 2),
                    child: Icon(
                      Icons.chevron_right_rounded,
                      size: 20,
                      color: mutedInk,
                    ),
                  ),
                ],
              ),
              if (awaitingProof) ...[
                const SizedBox(height: 11),
                if (canSubmit)
                  SizedBox(
                    width: double.infinity,
                    child: FilledButton.icon(
                      onPressed: onComplete,
                      style: FilledButton.styleFrom(
                        backgroundColor: brandGreen,
                        minimumSize: const Size.fromHeight(40),
                        shape: RoundedRectangleBorder(
                          borderRadius: BorderRadius.circular(11),
                        ),
                      ),
                      icon: const Icon(Icons.cloud_upload_outlined, size: 17),
                      label: const Text(
                        'Complete task',
                        style: TextStyle(
                          fontSize: 12.5,
                          fontWeight: FontWeight.w800,
                        ),
                      ),
                    ),
                  )
                else
                  _InlineNote(
                    icon: Icons.lock_clock_rounded,
                    color: _goldTone,
                    text:
                        'This task closed before a proof was uploaded. Only '
                        'tasks published today accept a proof.',
                  ),
              ],
              if (rejected && reason.isNotEmpty) ...[
                const SizedBox(height: 10),
                _InlineNote(
                  icon: Icons.report_gmailerrorred_rounded,
                  color: _redTone,
                  text: reason,
                  maxLines: 3,
                ),
              ],
              if (approved) ...[
                const SizedBox(height: 10),
                Row(
                  children: [
                    const Icon(
                      Icons.check_circle_rounded,
                      size: 16,
                      color: brandGreen,
                    ),
                    const SizedBox(width: 6),
                    Text(
                      awarded.isEmpty
                          ? 'Paid to your sponsored wallet'
                          : 'Earned $awarded',
                      style: theme.textTheme.bodySmall?.copyWith(
                        color: brandGreen,
                        fontWeight: FontWeight.w700,
                      ),
                    ),
                  ],
                ),
              ],
            ],
          ),
        ),
      ),
    );
  }

  /// "Facebook · opened 3h ago" — the platform and the date that matters for
  /// this row.
  String _metaLine(Map<String, dynamic> row) {
    final task = _task;
    final platform = (task?['task_type_label'] ?? 'Sponsored').toString();
    final status = (row['status'] ?? 'opened').toString();
    final stamp = status == 'opened'
        ? row['opened_at']
        : status == 'pending'
        ? row['proof_uploaded_at']
        : row['decided_at'];
    final date = _parseDate(stamp);
    if (date == null) return platform;
    final prefix = status == 'opened'
        ? 'opened '
        : status == 'pending'
        ? 'submitted '
        : 'decided ';
    return '$platform · $prefix${_relativeAgo(date)}';
  }
}

class _TaskThumbnail extends StatelessWidget {
  const _TaskThumbnail({required this.task});

  final Map<String, dynamic>? task;

  @override
  Widget build(BuildContext context) {
    final raw = (task?['share_image'] ?? '').toString().trim();
    final url = raw.isEmpty ? null : MediaUrl.resolve(raw);
    final fallback = Container(
      color: const Color(0xFFEAF2EC),
      child: const Icon(Icons.campaign_rounded, color: brandGreen, size: 22),
    );

    return ClipRRect(
      borderRadius: BorderRadius.circular(12),
      child: SizedBox(
        width: 54,
        height: 54,
        child: url == null
            ? fallback
            : CachedNetworkImage(
                imageUrl: url,
                fit: BoxFit.cover,
                fadeInDuration: const Duration(milliseconds: 180),
                placeholder: (_, _) => fallback,
                errorWidget: (_, _, _) => fallback,
              ),
      ),
    );
  }
}

class _StatusPill extends StatelessWidget {
  const _StatusPill({required this.row});

  final Map<String, dynamic> row;

  @override
  Widget build(BuildContext context) {
    final tone = (row['status_tone'] ?? 'muted').toString();
    final color = switch (tone) {
      'green' => brandGreen,
      'gold' => _goldTone,
      'red' => _redTone,
      _ => mutedInk,
    };
    final label = (row['status_label'] ?? row['status'] ?? '').toString();

    return Container(
      padding: const EdgeInsets.symmetric(horizontal: 9, vertical: 4),
      decoration: BoxDecoration(
        color: color.withValues(alpha: .12),
        borderRadius: BorderRadius.circular(20),
      ),
      child: Text(
        label,
        style: TextStyle(
          fontSize: 10.5,
          fontWeight: FontWeight.w800,
          color: color,
        ),
      ),
    );
  }
}

class _InlineNote extends StatelessWidget {
  const _InlineNote({
    required this.icon,
    required this.color,
    required this.text,
    this.maxLines,
  });

  final IconData icon;
  final Color color;
  final String text;
  final int? maxLines;

  @override
  Widget build(BuildContext context) {
    return Container(
      width: double.infinity,
      padding: const EdgeInsets.symmetric(horizontal: 11, vertical: 9),
      decoration: BoxDecoration(
        color: color.withValues(alpha: .08),
        borderRadius: BorderRadius.circular(11),
      ),
      child: Row(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          Icon(icon, size: 15, color: color),
          const SizedBox(width: 8),
          Expanded(
            child: Text(
              text,
              maxLines: maxLines,
              overflow: maxLines == null ? null : TextOverflow.ellipsis,
              style: TextStyle(
                fontSize: 11.5,
                height: 1.42,
                color: color,
                fontWeight: FontWeight.w600,
              ),
            ),
          ),
        ],
      ),
    );
  }
}

/// The full record for one submission, opened from its card.
///
/// Pops `'complete'` or `'open'` so the list can hand the task back to the task
/// page — a sheet cannot push a route without fighting the keyboard scope.
class _SubmissionSheet extends StatelessWidget {
  const _SubmissionSheet({required this.row});

  final Map<String, dynamic> row;

  Map<String, dynamic>? get _task {
    final task = row['task'];
    return task is Map ? Map<String, dynamic>.from(task) : null;
  }

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);
    final task = _task;
    final status = (row['status'] ?? 'opened').toString();
    final canSubmit = row['can_submit_proof'] == true;
    final reason = (row['decision_reason'] ?? '').toString().trim();
    final code = _decisionLabel((row['decision_code'] ?? '').toString());
    final posterRaw = (task?['share_image'] ?? '').toString().trim();
    final poster = posterRaw.isEmpty ? null : MediaUrl.resolve(posterRaw);

    return SingleChildScrollView(
      padding: const EdgeInsets.fromLTRB(18, 10, 18, 22),
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          Center(
            child: Container(
              width: 42,
              height: 4,
              decoration: BoxDecoration(
                color: const Color(0xFFD8DEDA),
                borderRadius: BorderRadius.circular(20),
              ),
            ),
          ),
          const SizedBox(height: 16),
          if (poster != null) ...[
            ClipRRect(
              borderRadius: BorderRadius.circular(14),
              child: SizedBox(
                width: double.infinity,
                height: 150,
                child: CachedNetworkImage(
                  imageUrl: poster,
                  fit: BoxFit.cover,
                  errorWidget: (_, _, _) => Container(
                    color: const Color(0xFFEAF2EC),
                    alignment: Alignment.center,
                    child: const Icon(
                      Icons.image_not_supported_outlined,
                      color: brandGreen,
                    ),
                  ),
                ),
              ),
            ),
            const SizedBox(height: 16),
          ],
          Row(
            crossAxisAlignment: CrossAxisAlignment.start,
            children: [
              Expanded(
                child: Text(
                  (task?['title'] ?? 'Sponsored task').toString(),
                  style: theme.textTheme.titleMedium?.copyWith(
                    fontWeight: FontWeight.w800,
                    color: ink,
                  ),
                ),
              ),
              const SizedBox(width: 10),
              _StatusPill(row: row),
            ],
          ),
          const SizedBox(height: 4),
          Text(
            (task?['task_type_label'] ?? 'Sponsored').toString(),
            style: theme.textTheme.bodySmall?.copyWith(color: mutedInk),
          ),
          const SizedBox(height: 16),
          _DetailRow(
            icon: Icons.event_available_rounded,
            label: 'Opened',
            value: _friendly(row['opened_at']) ?? 'Not recorded',
          ),
          _DetailRow(
            icon: Icons.cloud_done_rounded,
            label: 'Proof uploaded',
            value: _friendly(row['proof_uploaded_at']) ?? 'Not uploaded yet',
          ),
          _DetailRow(
            icon: Icons.timelapse_rounded,
            label: 'Time on task',
            value: (row['spent_label'] ?? '—').toString(),
          ),
          _DetailRow(
            icon: Icons.gavel_rounded,
            label: 'Decided',
            value: _friendly(row['decided_at']) ?? 'Waiting',
          ),
          _DetailRow(
            icon: Icons.savings_outlined,
            label: 'Reward offered',
            value: (row['reward_label'] ?? '—').toString(),
          ),
          _DetailRow(
            icon: Icons.account_balance_wallet_outlined,
            label: 'Paid to wallet',
            value: (row['awarded_label'] ?? '—').toString(),
            emphasise: status == 'approved',
          ),
          if (code.isNotEmpty)
            _DetailRow(
              icon: Icons.info_outline_rounded,
              label: 'Decision',
              value: code,
            ),
          if (reason.isNotEmpty) ...[
            const SizedBox(height: 6),
            Container(
              width: double.infinity,
              padding: const EdgeInsets.all(13),
              decoration: BoxDecoration(
                color: (status == 'approved' ? brandGreen : _redTone)
                    .withValues(alpha: .07),
                borderRadius: BorderRadius.circular(12),
              ),
              child: Column(
                crossAxisAlignment: CrossAxisAlignment.start,
                children: [
                  Text(
                    status == 'approved' ? 'Note from the team' : 'Why',
                    style: TextStyle(
                      fontSize: 11,
                      fontWeight: FontWeight.w800,
                      color: status == 'approved' ? brandGreen : _redTone,
                    ),
                  ),
                  const SizedBox(height: 5),
                  Text(
                    reason,
                    style: const TextStyle(
                      fontSize: 12.5,
                      height: 1.5,
                      color: ink,
                    ),
                  ),
                ],
              ),
            ),
          ],
          const SizedBox(height: 18),
          if (canSubmit)
            SizedBox(
              width: double.infinity,
              child: FilledButton.icon(
                onPressed: () => Navigator.of(context).pop('complete'),
                style: FilledButton.styleFrom(
                  backgroundColor: brandGreen,
                  minimumSize: const Size.fromHeight(48),
                  shape: RoundedRectangleBorder(
                    borderRadius: BorderRadius.circular(13),
                  ),
                ),
                icon: const Icon(Icons.cloud_upload_outlined, size: 18),
                label: const Text(
                  'Complete task',
                  style: TextStyle(fontWeight: FontWeight.w800),
                ),
              ),
            )
          else if (status == 'opened')
            Container(
              width: double.infinity,
              padding: const EdgeInsets.all(12),
              decoration: BoxDecoration(
                color: _goldTone.withValues(alpha: .08),
                borderRadius: BorderRadius.circular(12),
              ),
              child: const Text(
                'This task can no longer be completed: a proof is accepted only '
                'while the task is live on the day it was published.',
                style: TextStyle(
                  fontSize: 11.5,
                  height: 1.45,
                  color: _goldTone,
                  fontWeight: FontWeight.w600,
                ),
              ),
            )
          else
            SizedBox(
              width: double.infinity,
              child: OutlinedButton.icon(
                onPressed: () => Navigator.of(context).pop('open'),
                style: OutlinedButton.styleFrom(
                  minimumSize: const Size.fromHeight(46),
                  shape: RoundedRectangleBorder(
                    borderRadius: BorderRadius.circular(13),
                  ),
                ),
                icon: const Icon(Icons.open_in_new_rounded, size: 17),
                label: const Text('Open the task page'),
              ),
            ),
          const SizedBox(height: 6),
          Center(
            child: TextButton(
              onPressed: () => Navigator.of(context).pop(),
              child: const Text('Close'),
            ),
          ),
        ],
      ),
    );
  }
}

class _DetailRow extends StatelessWidget {
  const _DetailRow({
    required this.icon,
    required this.label,
    required this.value,
    this.emphasise = false,
  });

  final IconData icon;
  final String label;
  final String value;
  final bool emphasise;

  @override
  Widget build(BuildContext context) {
    return Padding(
      padding: const EdgeInsets.only(bottom: 10),
      child: Row(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          Icon(icon, size: 15, color: mutedInk),
          const SizedBox(width: 10),
          Expanded(
            child: Text(
              label,
              style: const TextStyle(fontSize: 12, color: mutedInk),
            ),
          ),
          const SizedBox(width: 10),
          Flexible(
            child: Text(
              value,
              textAlign: TextAlign.right,
              style: TextStyle(
                fontSize: 12.5,
                fontWeight: FontWeight.w700,
                color: emphasise ? brandGreen : ink,
              ),
            ),
          ),
        ],
      ),
    );
  }
}

class _ErrorState extends StatelessWidget {
  const _ErrorState({required this.message, required this.onRetry});

  final String message;
  final VoidCallback onRetry;

  @override
  Widget build(BuildContext context) {
    return Padding(
      padding: const EdgeInsets.symmetric(vertical: 44),
      child: Column(
        children: [
          const Icon(Icons.cloud_off_rounded, size: 42, color: mutedInk),
          const SizedBox(height: 12),
          Text(message, textAlign: TextAlign.center),
          const SizedBox(height: 8),
          TextButton.icon(
            onPressed: onRetry,
            icon: const Icon(Icons.refresh_rounded),
            label: const Text('Try again'),
          ),
        ],
      ),
    );
  }
}

class _EmptyState extends StatelessWidget {
  const _EmptyState({required this.filtered, required this.onBrowse});

  final bool filtered;
  final VoidCallback onBrowse;

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);
    return Padding(
      padding: const EdgeInsets.symmetric(vertical: 44),
      child: Column(
        children: [
          Container(
            width: 66,
            height: 66,
            decoration: BoxDecoration(
              color: const Color(0xFFEAF2EC),
              shape: BoxShape.circle,
            ),
            child: const Icon(
              Icons.campaign_outlined,
              size: 30,
              color: brandGreen,
            ),
          ),
          const SizedBox(height: 14),
          Text(
            filtered ? 'Nothing in this filter' : 'No sponsored tasks yet',
            style: theme.textTheme.titleSmall?.copyWith(
              fontWeight: FontWeight.w800,
              color: ink,
            ),
          ),
          const SizedBox(height: 6),
          Text(
            filtered
                ? 'Choose another filter to see the rest of your tasks.'
                : 'Task you open on the dashboard appears here with its proof '
                      'and decision.',
            textAlign: TextAlign.center,
            style: theme.textTheme.bodySmall?.copyWith(
              color: mutedInk,
              height: 1.5,
            ),
          ),
          const SizedBox(height: 10),
          TextButton(
            onPressed: onBrowse,
            child: const Text('Back to the dashboard'),
          ),
        ],
      ),
    );
  }
}

const Color _goldTone = Color(0xFF8A6D3B);
const Color _redTone = Color(0xFFB42318);

DateTime? _parseDate(dynamic value) {
  final text = value?.toString() ?? '';
  if (text.isEmpty) return null;
  return DateTime.tryParse(text)?.toLocal();
}

String? _friendly(dynamic value) {
  final date = _parseDate(value);
  if (date == null) return null;

  final now = DateTime.now();
  final day = DateTime(date.year, date.month, date.day);
  final today = DateTime(now.year, now.month, now.day);
  final time =
      '${date.hour.toString().padLeft(2, '0')}:'
      '${date.minute.toString().padLeft(2, '0')}';

  if (day == today) return 'Today, $time';
  if (day == today.subtract(const Duration(days: 1))) {
    return 'Yesterday, $time';
  }
  return '${date.day.toString().padLeft(2, '0')} '
      '${_months[date.month - 1]} ${date.year}, $time';
}

String _relativeAgo(DateTime date) {
  final diff = DateTime.now().difference(date);
  if (diff.inMinutes < 1) return 'just now';
  if (diff.inMinutes < 60) return '${diff.inMinutes}m ago';
  if (diff.inHours < 24) return '${diff.inHours}h ago';
  if (diff.inDays == 1) return 'yesterday';
  if (diff.inDays < 7) return '${diff.inDays}d ago';
  return '${date.day.toString().padLeft(2, '0')} '
      '${_months[date.month - 1]} ${date.year}';
}

/// Human wording for the codes the approver writes, so the sheet explains a
/// rejection instead of echoing `insufficient_time`.
String _decisionLabel(String code) {
  if (code.trim().isEmpty) return '';
  return switch (code.trim().toLowerCase()) {
    'app_auto_approved' => 'Approved automatically',
    'missing_proof' => 'No proof image attached',
    'insufficient_time' => 'Too little time spent on the task',
    'manual_approved' => 'Approved by the team',
    'manual_rejected' => 'Rejected by the team',
    _ => code.replaceAll('_', ' '),
  };
}

const List<String> _months = [
  'Jan',
  'Feb',
  'Mar',
  'Apr',
  'May',
  'Jun',
  'Jul',
  'Aug',
  'Sep',
  'Oct',
  'Nov',
  'Dec',
];
