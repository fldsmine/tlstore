import 'dart:async';

import 'package:file_picker/file_picker.dart';
import 'package:flutter/material.dart';
import 'package:flutter/services.dart';
import 'package:http/http.dart' as http;

import '../../../../services/auth_api.dart';
import '../../../marketplace/presentation/widgets/listing_components.dart';
import '../../../../services/media_url.dart';
import '../../../../utils/receipt_delivery.dart';
import '../../../../widgets/auth_components.dart';
import '../../../../widgets/task_completion_page.dart';

/// One sponsored task, end to end.
///
/// The page is the member's whole job: read the instructions, download the
/// poster, copy the message, post it, then upload a screenshot. Opening it tells
/// the server to start the clock — the approval rule compares how long the
/// member stayed here with `app.auto_approve_sponsor_task.spent_time`, so the
/// page keeps a local stopwatch as well and sends it with the proof.
class SponsoredTaskScreen extends StatefulWidget {
  const SponsoredTaskScreen({
    super.key,
    required this.api,
    required this.token,
    required this.taskId,
    required this.user,
    this.initialTask,
  });

  final AuthApi api;
  final String token;

  /// The task's id, so a deep link or a reload can fetch it.
  final Object taskId;

  /// The signed-in account, used by the completion page.
  final Map<String, dynamic> user;

  /// The row the dashboard already has, so the page opens without a round trip.
  final Map<String, dynamic>? initialTask;

  @override
  State<SponsoredTaskScreen> createState() => _SponsoredTaskScreenState();
}

class _SponsoredTaskScreenState extends State<SponsoredTaskScreen> {
  Map<String, dynamic>? _task;
  Map<String, dynamic>? _submission;
  bool _enabled = true;
  bool _available = true;

  /// The member opened this task before but never uploaded a proof, and the
  /// task can still take one. The upload form is shown again instead of a
  /// "proof received" notice for a proof that does not exist.
  bool _canSubmitProof = false;
  bool _loading = true;
  bool _sending = false;
  bool _downloading = false;
  String? _error;

  PlatformFile? _proof;

  /// Server-mirrored timer, started when the page is announced to the API.
  final Stopwatch _onPage = Stopwatch();

  @override
  void initState() {
    super.initState();
    _task = widget.initialTask;
    unawaited(_load());
  }

  @override
  void dispose() {
    _onPage.stop();
    super.dispose();
  }

  Future<void> _load() async {
    setState(() {
      _loading = _task == null;
      _error = null;
    });

    try {
      final response = await widget.api.sponsoredTask(
        widget.token,
        widget.taskId,
      );
      final enabled = response['enabled'] != false;
      final data = response['data'];

      if (!mounted) return;

      if (!enabled) {
        setState(() {
          _enabled = false;
          _loading = false;
        });
        return;
      }

      if (data is! Map) {
        setState(() {
          _loading = false;
          _error = 'This sponsored task could not be found.';
        });
        return;
      }

      final task = data.map((key, value) => MapEntry(key.toString(), value));
      final submission = task['submission'] is Map
          ? (task['submission'] as Map).map(
              (key, value) => MapEntry(key.toString(), value),
            )
          : null;

      final canSubmitProof = task['can_submit_proof'] == true;

      setState(() {
        _task = task;
        _submission = submission;
        _canSubmitProof = canSubmitProof;
        // A late proof reopens the form; anything else keeps the page closed
        // once the member has a submission.
        _available =
            canSubmitProof || (task['available'] != false && submission == null);
        _loading = false;
      });

      if (_available) await _announceOpen();
    } on AuthException catch (error) {
      if (!mounted) return;
      setState(() {
        _loading = false;
        _error = error.message;
      });
    }
  }

  /// Starts the server's timer. A failure here is not fatal: the proof still
  /// goes through and the server falls back to the seconds we send with it.
  Future<void> _announceOpen() async {
    if (_onPage.isRunning) return;

    try {
      await widget.api.openSponsoredTask(widget.token, widget.taskId);
      _onPage
        ..reset()
        ..start();
    } on AuthException {
      // Keep the page usable; the stopwatch still tracks local time.
      if (!_onPage.isRunning) {
        _onPage
          ..reset()
          ..start();
      }
    }
  }

  String get _message {
    final task = _task ?? const <String, dynamic>{};
    final text = (task['share_message'] ?? '').toString().trim();
    final link = (task['task_url'] ?? '').toString().trim();
    if (text.isEmpty && link.isEmpty) return '';
    if (link.isEmpty) return text;
    return text.isEmpty ? link : '$text\n$link';
  }

  String get _posterUrl =>
      MediaUrl.resolve((_task?['share_image'] ?? '').toString()) ?? '';

  String get _rewardLabel {
    final task = _task ?? const <String, dynamic>{};
    final currency = (task['currency'] ?? 'USD').toString().toUpperCase();
    final amount = task['task_reward'];
    final value = amount is num
        ? amount
        : num.tryParse(amount?.toString() ?? '') ?? 0;
    return '${_symbolFor(currency)}${value.toStringAsFixed(2)}';
  }

  static String _symbolFor(String currency) => switch (currency) {
    'NGN' => '₦',
    'USD' => r'$',
    'GBP' => '£',
    'EUR' => '€',
    'GHS' => '₵',
    'KES' => 'KSh ',
    _ => '$currency ',
  };

  Future<void> _copyMessage() async {
    final message = _message;
    if (message.isEmpty) {
      showAuthMessage(context, 'This task has no message to copy.');
      return;
    }
    await Clipboard.setData(ClipboardData(text: message));
    if (mounted) showAuthMessage(context, 'Message copied. Paste it in your post.');
  }

  /// Downloads the poster to the member's device (a browser download on web).
  Future<void> _downloadImage() async {
    final url = _posterUrl;
    if (url.isEmpty) {
      showAuthMessage(context, 'This task has no image to download.');
      return;
    }

    setState(() => _downloading = true);
    try {
      final response = await http
          .get(Uri.parse(url))
          .timeout(const Duration(seconds: 45));
      if (response.statusCode < 200 || response.statusCode >= 300) {
        throw const AuthException('The image could not be downloaded.');
      }

      // The same delivery the withdrawal receipt uses: a browser download on
      // web, the gallery (or the share sheet) on a phone.
      final delivery = await deliverImageReceipt(
        response.bodyBytes,
        _fileName(url),
      );

      if (!mounted) return;
      showAuthMessage(
        context,
        switch (delivery) {
          ImageReceiptDeliveryResult.gallery =>
            'Image saved to your gallery. Share it with the copied message.',
          ImageReceiptDeliveryResult.shared =>
            'Image ready. Share it with the copied message.',
          ImageReceiptDeliveryResult.downloaded =>
            'Image downloaded. Share it with the copied message.',
        },
      );
    } on AuthException catch (error) {
      if (mounted) showAuthMessage(context, error.message);
    } catch (_) {
      if (mounted) {
        showAuthMessage(context, 'The image could not be downloaded.');
      }
    } finally {
      if (mounted) setState(() => _downloading = false);
    }
  }

  String _fileName(String url) {
    final path = Uri.tryParse(url)?.path ?? '';
    final last = path.split('/').last;
    if (last.contains('.')) return last;
    return 'sponsored-task-${widget.taskId}.jpg';
  }

  Future<void> _pickProof() async {
    try {
      final result = await FilePicker.platform.pickFiles(
        type: FileType.image,
        allowMultiple: false,
        withData: true,
      );
      if (!mounted) return;
      final file = result?.files.single;
      if (file == null) return;
      if (file.size > 10 * 1024 * 1024) {
        showAuthMessage(context, 'Choose a screenshot smaller than 10 MB.');
        return;
      }
      if (file.bytes == null) {
        showAuthMessage(
          context,
          'Could not read that image. Choose another screenshot.',
        );
        return;
      }
      setState(() => _proof = file);
    } on PlatformException {
      if (mounted) {
        showAuthMessage(context, 'Could not open your photos. Please try again.');
      }
    }
  }

  Future<void> _uploadProof() async {
    final proof = _proof;
    if (proof == null) {
      showAuthMessage(context, 'Choose the screenshot of your post first.');
      return;
    }
    final bytes = proof.bytes;
    if (bytes == null) {
      showAuthMessage(context, 'Could not read that image. Choose another one.');
      return;
    }

    setState(() => _sending = true);
    try {
      // The proof carries the local stopwatch reading. The server uses it only
      // when it has no start time of its own, so a failed "open" call does not
      // cost an honest member their reward.
      await widget.api.submitSponsoredTask(
        token: widget.token,
        taskId: widget.taskId,
        proofBytes: bytes,
        fileName: proof.name,
        spentSeconds: _onPage.elapsed.inSeconds,
      );

      if (!mounted) return;
      await Navigator.of(context).pushReplacement(
        MaterialPageRoute<void>(
          builder: (_) => TaskCompletionPage(
            api: widget.api,
            token: widget.token,
            user: widget.user,
            taskLabel: 'Sponsored task',
          ),
        ),
      );
    } on AuthException catch (error) {
      if (mounted) showAuthMessage(context, error.message);
    } finally {
      if (mounted) setState(() => _sending = false);
    }
  }

  @override
  Widget build(BuildContext context) {
    return Scaffold(
      backgroundColor: Theme.of(context).scaffoldBackgroundColor,
      appBar: AppBar(
        backgroundColor: Theme.of(context).scaffoldBackgroundColor,
        title: const Text(
          'Sponsored task',
          style: TextStyle(fontWeight: FontWeight.w800),
        ),
      ),
      body: _buildBody(),
    );
  }

  Widget _buildBody() {
    if (_loading) {
      return const Center(
        child: CircularProgressIndicator(color: brandGreen),
      );
    }

    if (!_enabled) {
      return _notice(
        icon: Icons.rocket_launch_outlined,
        title: 'Sponsored tasks are not available',
        body:
            'This feature is switched off right now. Please check back later — your dashboard will show new tasks as soon as it is back.',
      );
    }

    final task = _task;
    if (task == null) {
      return _notice(
        icon: Icons.error_outline_rounded,
        title: 'Task unavailable',
        body: _error ?? 'This sponsored task could not be found.',
      );
    }

    if (_submission != null && !_canSubmitProof) return _buildSubmission(task);
    if (!_available) {
      return _notice(
        icon: Icons.schedule_rounded,
        title: 'This task has ended',
        body:
            'Only tasks published today are open, and each task can be done once. Your dashboard lists whatever is open now.',
      );
    }

    return ListView(
      padding: const EdgeInsets.fromLTRB(18, 4, 18, 28),
      children: [
        if (_canSubmitProof) ...[
          const _ResumeNotice(),
          const SizedBox(height: 12),
        ],
        _buildHeader(task),
        if ((task['instruction'] ?? '').toString().trim().isNotEmpty) ...[
          const SizedBox(height: 14),
          _buildInstruction(task),
        ],
        const SizedBox(height: 18),
        _buildImageCard(),
        const SizedBox(height: 16),
        _buildMessageCard(),
        const SizedBox(height: 18),
        _buildProofCard(),
        const SizedBox(height: 16),
        FilledButton.icon(
          onPressed: _sending ? null : _uploadProof,
          style: FilledButton.styleFrom(
            backgroundColor: brandGreen,
            minimumSize: const Size.fromHeight(52),
            shape: RoundedRectangleBorder(
              borderRadius: BorderRadius.circular(14),
            ),
          ),
          icon: _sending
              ? const SizedBox(
                  width: 18,
                  height: 18,
                  child: CircularProgressIndicator(
                    strokeWidth: 2,
                    color: Colors.white,
                  ),
                )
              : const Icon(Icons.cloud_upload_outlined),
          label: Text(
            _sending ? 'Uploading proof…' : 'Upload proof',
            style: const TextStyle(fontWeight: FontWeight.w800),
          ),
        ),
        const SizedBox(height: 12),
        Text(
          'Your proof is checked automatically. The reward is paid into your sponsored wallet once it is approved, and a post that was made before the task page had your attention for long enough is not accepted.',
          style: const TextStyle(color: mutedInk, fontSize: 11.5, height: 1.45),
          textAlign: TextAlign.center,
        ),
      ],
    );
  }

  Widget _buildHeader(Map<String, dynamic> task) {
    final type = (task['task_type'] ?? 'facebook').toString();
    final hint = (task['share_hint'] ?? '').toString();
    return DetailCard(
      children: [
        Row(
          crossAxisAlignment: CrossAxisAlignment.start,
          children: [
            _platformIcon(type, size: 34),
            const SizedBox(width: 12),
            Expanded(
              child: Column(
                crossAxisAlignment: CrossAxisAlignment.start,
                children: [
                  Text(
                    (task['title'] ?? 'Sponsored task').toString(),
                    style: const TextStyle(
                      fontSize: 17,
                      fontWeight: FontWeight.w800,
                      color: ink,
                    ),
                  ),
                  if (hint.isNotEmpty) ...[
                    const SizedBox(height: 5),
                    Text(
                      hint,
                      style: const TextStyle(
                        color: mutedInk,
                        fontSize: 12,
                        height: 1.4,
                      ),
                    ),
                  ],
                ],
              ),
            ),
          ],
        ),
        const SizedBox(height: 12),
        Wrap(
          spacing: 8,
          runSpacing: 8,
          children: [
            _chip(
              icon: Icons.account_balance_wallet_outlined,
              label: _rewardLabel,
              tone: const Color(0xFFE4F6E9),
              foreground: brandGreen,
            ),
            _chip(
              icon: Icons.savings_outlined,
              label: 'Sponsored wallet',
              tone: const Color(0xFFF1F4F0),
              foreground: ink,
            ),
            if ((task['task_type_label'] ?? '').toString().isNotEmpty)
              _chip(
                icon: Icons.public_rounded,
                label: (task['task_type_label'] ?? '').toString(),
                tone: const Color(0xFFF1F4F0),
                foreground: ink,
              ),
          ],
        ),
      ],
    );
  }

  Widget _buildInstruction(Map<String, dynamic> task) => DetailCard(
    children: [
      const Text(
        'How to do this task',
        style: TextStyle(fontWeight: FontWeight.w800, color: ink),
      ),
      const SizedBox(height: 8),
      Text(
        (task['instruction'] ?? '').toString(),
        style: const TextStyle(color: mutedInk, height: 1.5, fontSize: 12.5),
      ),
    ],
  );

  Widget _buildImageCard() {
    final url = _posterUrl;
    return DetailCard(
      children: [
        const _SectionLabel('Download & share this image'),
        const SizedBox(height: 12),
        if (url.isEmpty)
          const Padding(
            padding: EdgeInsets.symmetric(vertical: 18),
            child: Text(
              'This task has no poster. Share the message instead.',
              style: TextStyle(color: mutedInk, fontSize: 12),
            ),
          )
        else
          ClipRRect(
            borderRadius: BorderRadius.circular(14),
            child: Image.network(
              url,
              height: 260,
              width: double.infinity,
              fit: BoxFit.cover,
              errorBuilder: (context, error, stack) => Container(
                height: 160,
                alignment: Alignment.center,
                color: const Color(0xFFF1F4F0),
                child: const Text(
                  'The poster could not be loaded.',
                  style: TextStyle(color: mutedInk, fontSize: 12),
                ),
              ),
            ),
          ),
        const SizedBox(height: 12),
        OutlinedButton.icon(
          onPressed: _downloading || url.isEmpty ? null : _downloadImage,
          icon: _downloading
              ? const SizedBox(
                  width: 16,
                  height: 16,
                  child: CircularProgressIndicator(strokeWidth: 2),
                )
              : const Icon(Icons.download_rounded),
          label: Text(_downloading ? 'Downloading…' : 'Download image'),
        ),
      ],
    );
  }

  Widget _buildMessageCard() {
    final message = ( _task?['share_message'] ?? '').toString().trim();
    final link = (_task?['task_url'] ?? '').toString().trim();
    return DetailCard(
      children: [
        const _SectionLabel('Copy & post this message'),
        const SizedBox(height: 12),
        Container(
          width: double.infinity,
          padding: const EdgeInsets.all(14),
          decoration: BoxDecoration(
            color: const Color(0xFFF7F9F7),
            borderRadius: BorderRadius.circular(12),
            border: Border.all(color: const Color(0xFFE6EAE5)),
          ),
          child: SelectableText(
            [message, link].where((part) => part.isNotEmpty).join('\n'),
            style: const TextStyle(height: 1.5, fontSize: 12.5, color: ink),
          ),
        ),
        const SizedBox(height: 12),
        OutlinedButton.icon(
          onPressed: _copyMessage,
          icon: const Icon(Icons.copy_rounded),
          label: const Text('Copy message'),
        ),
      ],
    );
  }

  Widget _buildProofCard() {
    return DetailCard(
      children: [
        const _SectionLabel('Upload proof'),
        const SizedBox(height: 8),
        const Text(
          'Screenshot the post once it is live and upload it here.',
          style: TextStyle(color: mutedInk, fontSize: 12, height: 1.4),
        ),
        const SizedBox(height: 12),
        OutlinedButton.icon(
          onPressed: _sending ? null : _pickProof,
          icon: const Icon(Icons.add_photo_alternate_outlined),
          label: Text(
            _proof == null ? 'Choose screenshot' : 'Change screenshot',
          ),
        ),
        if (_proof != null) ...[
          const SizedBox(height: 8),
          Row(
            children: [
              const Icon(Icons.image_outlined, size: 17, color: brandGreen),
              const SizedBox(width: 7),
              Expanded(
                child: Text(
                  _proof!.name,
                  maxLines: 1,
                  overflow: TextOverflow.ellipsis,
                  style: const TextStyle(color: mutedInk, fontSize: 11),
                ),
              ),
              IconButton(
                onPressed: _sending ? null : () => setState(() => _proof = null),
                icon: const Icon(Icons.close_rounded),
                tooltip: 'Remove screenshot',
              ),
            ],
          ),
        ],
      ],
    );
  }

  Widget _buildSubmission(Map<String, dynamic> task) {
    final submission = _submission ?? const <String, dynamic>{};
    final status = (submission['status'] ?? 'pending').toString();
    final approved = status == 'approved';
    final rejected = status == 'rejected';
    // Opened but never finished, and the door has closed (yesterday's task, a
    // paused one). Saying "proof received" here would be a lie.
    final neverFinished = status == 'opened';
    final reason = (submission['reason'] ?? '').toString();
    final awarded = submission['awarded_minor'];
    final currency = (submission['awarded_currency'] ?? 'USD').toString();

    final title = approved
        ? 'Approved'
        : rejected
        ? 'Not approved'
        : neverFinished
        ? 'Proof not uploaded'
        : 'Proof received';
    final body = approved
        ? 'The reward was added to your sponsored wallet ${awarded is num ? ' (${_symbolFor(currency)}${(awarded / 100).toStringAsFixed(2)})' : ''}.'
        : rejected
        ? (reason.isEmpty
              ? 'This proof was not accepted. Each sponsored task can only be done once.'
              : reason)
        : neverFinished
        ? 'You opened this task but no proof was uploaded. A proof is accepted '
              'only while the task is live on the day it was published, so this '
              'one can no longer be completed. Your history lists what is still open.'
        : 'Your proof is being checked. You will be notified once it is decided.';

    return _notice(
      icon: approved
          ? Icons.verified_rounded
          : rejected
          ? Icons.report_gmailerrorred_rounded
          : neverFinished
          ? Icons.upload_file_rounded
          : Icons.hourglass_top_rounded,
      title: title,
      body: body,
      tint: approved
          ? brandGreen
          : rejected
          ? const Color(0xFFB42318)
          : const Color(0xFF8A6D3B),
      onBack: () => Navigator.of(context).maybePop(),
      taskTitle: (task['title'] ?? '').toString(),
    );
  }

  Widget _notice({
    required IconData icon,
    required String title,
    required String body,
    Color tint = brandGreen,
    VoidCallback? onBack,
    String? taskTitle,
  }) {
    return Center(
      child: SingleChildScrollView(
        padding: const EdgeInsets.all(26),
        child: Column(
          mainAxisAlignment: MainAxisAlignment.center,
          crossAxisAlignment: CrossAxisAlignment.center,
          children: [
            Container(
              width: 74,
              height: 74,
              decoration: BoxDecoration(
                color: tint.withValues(alpha: .12),
                shape: BoxShape.circle,
              ),
              child: Icon(icon, color: tint, size: 34),
            ),
            const SizedBox(height: 18),
            Text(
              title,
              textAlign: TextAlign.center,
              style: const TextStyle(
                fontSize: 19,
                fontWeight: FontWeight.w800,
                color: ink,
              ),
            ),
            if (taskTitle != null && taskTitle.isNotEmpty) ...[
              const SizedBox(height: 6),
              Text(
                taskTitle,
                textAlign: TextAlign.center,
                style: const TextStyle(
                  fontSize: 12.5,
                  fontWeight: FontWeight.w700,
                  color: mutedInk,
                ),
              ),
            ],
            const SizedBox(height: 10),
            Text(
              body,
              textAlign: TextAlign.center,
              style: const TextStyle(color: mutedInk, height: 1.5, fontSize: 13),
            ),
            const SizedBox(height: 22),
            FilledButton(
              onPressed: onBack ?? () => Navigator.of(context).maybePop(),
              style: FilledButton.styleFrom(backgroundColor: brandGreen),
              child: const Text('Back to dashboard'),
            ),
          ],
        ),
      ),
    );
  }

  Widget _chip({
    required IconData icon,
    required String label,
    required Color tone,
    required Color foreground,
  }) => Container(
    padding: const EdgeInsets.symmetric(horizontal: 11, vertical: 7),
    decoration: BoxDecoration(
      color: tone,
      borderRadius: BorderRadius.circular(30),
    ),
    child: Row(
      mainAxisSize: MainAxisSize.min,
      children: [
        Icon(icon, size: 15, color: foreground),
        const SizedBox(width: 6),
        Text(
          label,
          style: TextStyle(
            color: foreground,
            fontSize: 12,
            fontWeight: FontWeight.w700,
          ),
        ),
      ],
    ),
  );

  static Widget _platformIcon(String type, {double size = 22}) {
    final (icon, color) = switch (type.toLowerCase()) {
      'telegram' => (Icons.send_rounded, const Color(0xFF229ED9)),
      'instagram' => (Icons.camera_alt_rounded, const Color(0xFFE1306C)),
      'tiktok' => (Icons.music_note_rounded, const Color(0xFF111111)),
      'whatsapp' => (Icons.chat_rounded, const Color(0xFF25D366)),
      'x' => (Icons.tag_rounded, const Color(0xFF111111)),
      'youtube' => (Icons.play_circle_fill_rounded, const Color(0xFFFF0000)),
      _ => (Icons.facebook_rounded, const Color(0xFF1877F2)),
    };

    return Container(
      width: size + 18,
      height: size + 18,
      decoration: BoxDecoration(
        color: color.withValues(alpha: .12),
        borderRadius: BorderRadius.circular(14),
      ),
      child: Icon(icon, color: color, size: size),
    );
  }
}

class _SectionLabel extends StatelessWidget {
  const _SectionLabel(this.text);

  final String text;

  @override
  Widget build(BuildContext context) => Text(
    text.toUpperCase(),
    style: const TextStyle(
      fontSize: 10.5,
      letterSpacing: .8,
      fontWeight: FontWeight.w800,
      color: mutedInk,
    ),
  );
}

/// Shown when the member already opened this task but never uploaded a proof.
///
/// Without it the page looks like a fresh task on a second visit, and the member
/// would not know why the clock is running from the first time they looked.
class _ResumeNotice extends StatelessWidget {
  const _ResumeNotice();

  @override
  Widget build(BuildContext context) {
    return Container(
      margin: const EdgeInsets.only(top: 8),
      padding: const EdgeInsets.all(13),
      decoration: BoxDecoration(
        color: brandGreen.withValues(alpha: .07),
        borderRadius: BorderRadius.circular(13),
      ),
      child: Row(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          const Icon(Icons.history_rounded, size: 18, color: brandGreen),
          const SizedBox(width: 10),
          Expanded(
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.start,
              children: [
                const Text(
                  'Finish what you started',
                  style: TextStyle(
                    fontSize: 12.5,
                    fontWeight: FontWeight.w800,
                    color: brandGreen,
                  ),
                ),
                const SizedBox(height: 3),
                Text(
                  'You opened this task before, so it left your dashboard. Post '
                  'the message and upload the proof below to claim the reward.',
                  style: TextStyle(
                    fontSize: 11.5,
                    height: 1.45,
                    color: ink.withValues(alpha: .8),
                  ),
                ),
              ],
            ),
          ),
        ],
      ),
    );
  }
}
