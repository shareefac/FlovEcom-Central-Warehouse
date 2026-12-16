<?php
// The staff chat (CW-1271; PLAN 4.1-4.14; docs/decisions.md CH1-CH40): the bubble at the bottom right and its panel, drawn by the layout only
// for a signed-in chat person while chat.mode is on (Chat\ChatWidget::frame). Hidden until app.js's block "chat" starts (html.js), so without
// the script nothing shows. The script reads everything from here: the addresses, the session's token (the form's csrf field), the paces and
// the rhythm (data-chat-*-ms: the script holds no number), the reader's staff id, the CW number prefixes this reader may open, the longest
// text and file, and every word it shows (Words::CHAT as data-chat-w-<code>, Words::CHAT_ERROR as data-chat-e-<code>: dev.md rules 17, 18).
// app.css keeps the whole widget off paper. Messages are put in by the script as text only, never as markup.
$cp = $chat['pace'];
?>
<div class="chat-widget" id="chat-widget" data-chat hidden data-chat-me="<?= $e($chat['me']) ?>" data-chat-poll="/ui/chat/poll" data-chat-people="/ui/chat/people" data-chat-history="/ui/chat/history" data-chat-send="/ui/chat/send" data-chat-edit="/ui/chat/edit" data-chat-delete="/ui/chat/delete" data-chat-read="/ui/chat/read" data-chat-ticket="/ui/chat/ticket" data-chat-file="/ui/chat/file" data-chat-privacy-ms="<?= $e($chat['privacy_ms']) ?>" data-chat-go="/ui/chat/go" data-chat-shut-ms="<?= $e($cp['shut']) ?>" data-chat-open-ms="<?= $e($cp['open']) ?>" data-chat-hidden-ms="<?= $e($cp['hidden']) ?>" data-chat-idle-ms="<?= $e($chat['idle_ms']) ?>" data-chat-active-ms="<?= $e($chat['active_ms']) ?>" data-chat-max-ms="<?= $e($chat['max_ms']) ?>" data-chat-slow-ms="<?= $e($chat['slow_ms']) ?>" data-chat-jitter-ms="<?= $e($chat['jitter_ms']) ?>" data-chat-edit-s="<?= $e($chat['edit_s']) ?>" data-chat-max-chars="<?= $e($chat['max_chars']) ?>" data-chat-max-bytes="<?= $e($chat['max_bytes']) ?>" data-chat-prefixes="<?= $e(implode(' ', $chat['prefixes'])) ?>" data-chat-today="<?= $e($chat['today']) ?>"<?php foreach (array_keys(\CW\Ui\Words::CHAT) as $code): ?> data-chat-w-<?= $e(str_replace('_', '-', $code)) ?>="<?= $word('CHAT', $code) ?>"<?php endforeach; ?><?php foreach (array_keys(\CW\Ui\Words::CHAT_ERROR) as $code): ?> data-chat-e-<?= $e(str_replace('_', '-', $code)) ?>="<?= $word('CHAT_ERROR', $code) ?>"<?php endforeach; ?>>
  <?php /* the icons the script copies into the list and the messages (edit, delete, the team room) */ ?>
  <div class="chat-icons" data-chat-icons hidden><svg data-chat-icon="pencil" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M4 20h4L18.5 9.5l-4-4L4 16v4z"/><path d="M13.5 6.5l4 4"/></svg><svg data-chat-icon="bin" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M5 7h14"/><path d="M9 7V4h6v3"/><path d="M6.5 7l1 13h9l1-13"/><path d="M10 11v6"/><path d="M14 11v6"/></svg><svg data-chat-icon="group" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M3 19c0-3.3 2.7-5.5 6-5.5s6 2.2 6 5.5"/><path d="M9 11a3 3 0 1 0 0-6 3 3 0 0 0 0 6z"/><path d="M16 13.6c2.6.4 5 2.3 5 5.4"/><path d="M15.5 10.8a2.6 2.6 0 0 0 0-5.1"/></svg></div>
  <button type="button" class="chat-bubble" data-chat-bubble aria-expanded="false" aria-controls="chat-panel" aria-label="<?= $word('CHAT', 'bubble') ?>"><span class="chat-mark" aria-hidden="true"></span><span class="chat-count" data-chat-count aria-hidden="true" hidden></span></button>
  <section class="chat-panel" id="chat-panel" role="dialog" aria-modal="false" aria-labelledby="chat-title" data-chat-panel hidden>
    <header class="chat-head">
      <button type="button" class="chat-icon chat-back" data-chat-back hidden><span aria-hidden="true">&#8249;</span><span class="visually-hidden"><?= $word('CHAT', 'back') ?></span></button>
      <h2 class="chat-title" id="chat-title" data-chat-title><?= $word('CHAT', 'title') ?></h2>
      <button type="button" class="chat-icon chat-sound" data-chat-sound aria-pressed="true" aria-label="<?= $word('CHAT', 'sound_on') ?>" title="<?= $word('CHAT', 'sound_on') ?>"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M4 9.5h3.5L12 5.5v13l-4.5-4H4z"/><path class="chat-i-on" d="M15.5 9a4 4 0 0 1 0 6M18 6.5a7.5 7.5 0 0 1 0 11"/><path class="chat-i-off" d="M16 9.5l5 5M21 9.5l-5 5"/></svg></button>
      <button type="button" class="chat-icon chat-close" data-chat-close><span aria-hidden="true">&#215;</span><span class="visually-hidden"><?= $word('CHAT', 'close') ?></span></button>
    </header>
    <p class="chat-sub" data-chat-sub hidden></p>
    <div class="chat-body" data-chat-body></div>
    <p class="chat-note" data-chat-note role="status" hidden></p>
    <form class="chat-form" data-chat-form method="post" action="/ui/chat/send" enctype="multipart/form-data" hidden>
      <input type="hidden" name="csrf" value="<?= $e($csrf) ?>">
      <div class="chat-picked" data-chat-picked hidden></div>
      <div class="chat-compose">
        <label class="visually-hidden" for="chat-text"><?= $word('CHAT', 'placeholder') ?></label>
        <textarea id="chat-text" name="text" rows="1" maxlength="<?= $e($chat['max_chars']) ?>" data-chat-text placeholder="<?= $word('CHAT', 'placeholder') ?>" autocomplete="off"></textarea>
        <label class="chat-attach" title="<?= $word('CHAT', 'attach') ?>"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M20.5 11.5l-8.2 8.2a5.2 5.2 0 0 1-7.4-7.4l8.5-8.5a3.5 3.5 0 0 1 5 5l-8.5 8.5a1.8 1.8 0 0 1-2.6-2.6l7.8-7.8"/></svg><span class="visually-hidden"><?= $word('CHAT', 'attach') ?></span><input type="file" name="file" data-chat-file accept="image/jpeg,image/png,image/webp,application/pdf,.xlsx,.docx,.csv,.txt"></label>
        <button type="submit" class="btn chat-send" data-chat-submit title="<?= $word('CHAT', 'send') ?>"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M21 3L10.5 13.5"/><path d="M21 3l-6.5 18-4-7.5L3 9.5z"/></svg><span class="visually-hidden"><?= $word('CHAT', 'send') ?></span></button>
      </div>
      <ul class="chat-mentions" id="chat-mentions" role="listbox" aria-label="<?= $word('CHAT', 'mention_list') ?>" data-chat-mentions hidden></ul>
    </form>
  </section>
</div>
