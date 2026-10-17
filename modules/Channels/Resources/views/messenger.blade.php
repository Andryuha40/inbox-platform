@extends('layouts.app')

@section('title', 'Мессенджеры')

@section('content')
@php
    // Задачи ставятся прямо из чата, если стоит модуль доски задач.
    $chTasks = \Route::has('taskboard.quick');
@endphp
<style>
    /* Раздел занимает окно целиком: без пустой полосы над ним и без прокрутки страницы. */
    #app > .content { margin-top: 0; }

    /* Свой display у блоков перебивает атрибут hidden — возвращаем ему силу. */
    .ch-app [hidden] { display: none !important; }
    .ch-app { display: flex; background: #fff; border-top: 1px solid #e3e8eb; min-height: 360px; overflow: hidden; }

    /* Список чатов */
    .ch-side { flex: 0 0 320px; max-width: 320px; border-right: 1px solid #e3e8eb; display: flex; flex-direction: column; background: #f7f9fa; }
    .ch-side-head { padding: 12px 12px 8px; }
    .ch-side-titlebar { display: flex; align-items: center; justify-content: space-between; gap: 8px; margin-bottom: 8px; }
    .ch-side-title { font-size: 18px; font-weight: 600; color: #2a3b47; }
    .ch-add { border: 0; background: var(--brand-accent, #3f6ea8); color: #fff; border-radius: 14px; font-size: 12px; padding: 4px 11px; }
    .ch-add:hover { background: var(--brand-accent-dark, #2f5586); }
    .ch-side-btns { display: flex; gap: 6px; }
    .ch-new { border: 1px solid var(--brand-accent, #3f6ea8); background: #fff; color: var(--brand-accent, #3f6ea8); border-radius: 14px; font-size: 12px; padding: 3px 10px; }
    .ch-new:hover { background: #eef3f8; }
    .ch-modal-info { background: #eef5fb; border-radius: 6px; padding: 8px 10px; margin-bottom: 10px; font-size: 13px; color: #2f4a63; }
    .ch-modal-intro { font-size: 12px; color: #6b7a86; margin-bottom: 10px; }

    /* Выбор бота и мессенджера */
    .ch-sources { display: flex; flex-wrap: wrap; gap: 6px; margin-bottom: 8px; }
    .ch-src { display: inline-flex; align-items: center; gap: 5px; max-width: 100%; border: 1px solid #d5dde3; background: #fff; border-radius: 14px; padding: 3px 10px; font-size: 12px; color: #4d5d6a; cursor: pointer; }
    .ch-src:hover { border-color: #b9c4cd; }
    .ch-src.ch-on { background: #dfe8f1; border-color: var(--brand-accent, #3f6ea8); color: #2f5586; font-weight: 600; }
    .ch-src.ch-off { opacity: .6; }
    .ch-src svg { width: 13px; height: 13px; fill: currentColor; flex-shrink: 0; }
    .ch-src-name { overflow: hidden; text-overflow: ellipsis; white-space: nowrap; max-width: 160px; }
    .ch-src-count { background: var(--brand-accent, #3f6ea8); color: #fff; border-radius: 8px; padding: 0 5px; font-size: 11px; line-height: 16px; font-weight: 600; }
    .ch-search { width: 100%; border: 1px solid #d5dde3; border-radius: 16px; padding: 6px 12px; outline: none; background: #fff; }
    .ch-search:focus { border-color: var(--brand-accent, #3f6ea8); }
    .ch-list { flex: 1; overflow-y: auto; }
    .ch-item { display: flex; gap: 10px; padding: 9px 12px; cursor: pointer; border-bottom: 1px solid #edf1f3; align-items: center; }
    .ch-item:hover { background: #eef2f5; }
    .ch-item.ch-active { background: #dfe8f1; }
    .ch-ava { flex: 0 0 40px; height: 40px; border-radius: 50%; color: #fff; display: flex; align-items: center; justify-content: center; font-weight: 600; font-size: 15px; }
    .ch-item-main { flex: 1; min-width: 0; }
    .ch-item-top { display: flex; justify-content: space-between; gap: 6px; }
    .ch-item-name { font-weight: 600; color: #2a3b47; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
    .ch-item-time { font-size: 12px; color: #8a96a0; flex-shrink: 0; }
    .ch-item-bottom { display: flex; justify-content: space-between; gap: 6px; align-items: center; }
    .ch-item-preview { font-size: 13px; color: #72808e; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
    .ch-item-preview .ch-you { color: #4d5d6a; }
    .ch-dot { flex-shrink: 0; min-width: 10px; height: 10px; border-radius: 5px; background: var(--brand-accent, #3f6ea8); }
    .ch-tag { font-size: 11px; color: #8a96a0; }
    .ch-item.ch-closed .ch-item-name { color: #72808e; font-weight: 500; }
    .ch-list-empty { padding: 30px 16px; color: #8a96a0; text-align: center; }

    /* Переписка */
    .ch-pane { flex: 1; min-width: 0; display: flex; flex-direction: column; background: #eef2f5; position: relative; }
    .ch-head { display: flex; align-items: center; gap: 10px; padding: 8px 14px; background: #fff; border-bottom: 1px solid #e3e8eb; min-height: 56px; }
    .ch-head .ch-ava { flex-basis: 36px; height: 36px; font-size: 14px; }
    .ch-head-main { flex: 1; min-width: 0; }
    .ch-head-name { font-weight: 600; color: #2a3b47; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
    .ch-head-sub { font-size: 12px; color: #8a96a0; }
    .ch-head-actions { display: flex; gap: 6px; flex-shrink: 0; }
    .ch-back { display: none; border: 0; background: none; font-size: 20px; color: #4d5d6a; padding: 0 6px 0 0; }
    .ch-feed { flex: 1; overflow-y: auto; padding: 14px 16px 8px; }
    .ch-day { text-align: center; margin: 10px 0; }
    .ch-day span { background: rgba(42, 59, 71, .08); color: #4d5d6a; font-size: 12px; padding: 3px 10px; border-radius: 10px; }
    .ch-msg { display: flex; margin: 3px 0; }
    .ch-msg.ch-out { justify-content: flex-end; }
    .ch-msg.ch-note { justify-content: center; }
    .ch-bubble { max-width: 70%; padding: 6px 10px 4px; border-radius: 12px; background: #fff; box-shadow: 0 1px 1px rgba(0,0,0,.06); word-wrap: break-word; overflow-wrap: anywhere; }
    .ch-in .ch-bubble { border-top-left-radius: 4px; }
    .ch-out .ch-bubble { background: #d9e6f4; border-top-right-radius: 4px; }
    .ch-note .ch-bubble { background: #fff6d6; max-width: 80%; font-size: 13px; }
    .ch-author { font-size: 12px; font-weight: 600; color: var(--brand-accent, #3f6ea8); margin-bottom: 2px; }
    .ch-note .ch-author { color: #8a6d1f; }
    .ch-text p { margin: 0 0 4px; }
    .ch-text p:last-child { margin-bottom: 0; }
    .ch-text img { max-width: 100%; }
    .ch-meta { font-size: 11px; color: #8a96a0; text-align: right; margin-top: 2px; white-space: nowrap; }
    .ch-pending .ch-meta::after { content: ' · отправляется…'; }
    .ch-failed { color: #c9302c; font-size: 12px; margin-top: 3px; }
    .ch-photos { display: flex; flex-wrap: wrap; gap: 4px; margin: 2px 0 4px; }
    .ch-photos img { max-width: 260px; max-height: 260px; border-radius: 8px; cursor: zoom-in; display: block; object-fit: cover; }
    /* Разворот по месту: по ширине ленты и не выше окна, без всплывающего окна. */
    .ch-photos img.ch-open { max-width: 100%; max-height: calc(100vh - 230px); cursor: zoom-out; object-fit: contain; }
    .ch-bubble.ch-wide { max-width: 92%; }
    .ch-file { display: flex; align-items: center; gap: 8px; padding: 6px 8px; margin: 2px 0 4px; background: rgba(255,255,255,.6); border-radius: 8px; color: #2a3b47; text-decoration: none; }
    .ch-file:hover { text-decoration: none; background: #fff; }
    .ch-file-ico { flex: 0 0 32px; height: 32px; border-radius: 50%; background: var(--brand-accent, #3f6ea8); color: #fff; display: flex; align-items: center; justify-content: center; }
    .ch-file-name { font-size: 13px; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; max-width: 220px; }
    .ch-file-size { font-size: 11px; color: #8a96a0; }
    .ch-placeholder { flex: 1; display: flex; align-items: center; justify-content: center; color: #8a96a0; padding: 20px; text-align: center; }

    /* Поле ввода */
    .ch-compose { background: #fff; border-top: 1px solid #e3e8eb; padding: 8px 10px; position: relative; }
    .ch-compose-row { display: flex; align-items: flex-end; gap: 6px; }
    .ch-iconbtn { flex: 0 0 38px; height: 38px; border: 0; background: none; border-radius: 50%; color: #6b7b88; font-size: 20px; line-height: 38px; padding: 0; cursor: pointer; }
    .ch-iconbtn:hover { background: #eef2f5; color: #2a3b47; }
    .ch-iconbtn.ch-on { color: var(--brand-accent, #3f6ea8); }
    .ch-input { flex: 1; resize: none; border: 1px solid #d5dde3; border-radius: 18px; padding: 8px 14px; max-height: 140px; min-height: 38px; line-height: 20px; outline: none; overflow-y: auto; }
    .ch-input:focus { border-color: var(--brand-accent, #3f6ea8); }
    .ch-send { flex: 0 0 38px; height: 38px; border: 0; border-radius: 50%; background: var(--brand-accent, #3f6ea8); color: #fff; font-size: 17px; padding: 0; cursor: pointer; }
    .ch-send:disabled { background: #b9c4cd; cursor: default; }
    .ch-send svg, .ch-iconbtn svg { width: 20px; height: 20px; vertical-align: middle; fill: currentColor; }
    .ch-files { display: flex; flex-wrap: wrap; gap: 6px; margin-bottom: 6px; }
    .ch-chip { display: flex; align-items: center; gap: 6px; background: #eef2f5; border-radius: 8px; padding: 4px 6px 4px 4px; font-size: 12px; max-width: 220px; }
    .ch-chip img { width: 36px; height: 36px; object-fit: cover; border-radius: 6px; }
    .ch-chip span { overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
    .ch-chip button { border: 0; background: none; color: #8a96a0; font-size: 16px; padding: 0 2px; line-height: 1; }
    .ch-error { color: #c9302c; font-size: 12px; margin: 0 0 6px 4px; }
    .ch-emoji { position: absolute; bottom: 54px; left: 10px; width: 320px; max-width: calc(100% - 20px); height: 230px; overflow-y: auto; background: #fff; border: 1px solid #d5dde3; border-radius: 10px; box-shadow: 0 4px 16px rgba(0,0,0,.12); padding: 6px; z-index: 5; display: grid; grid-template-columns: repeat(8, 1fr); }
    .ch-emoji button { border: 0; background: none; font-size: 22px; line-height: 34px; padding: 0; border-radius: 6px; cursor: pointer; }
    .ch-emoji button:hover { background: #eef2f5; }
    .ch-msg-task { visibility: hidden; align-self: center; border: 0; background: none; color: #8a96a0; padding: 2px 6px; font-size: 13px; }
    .ch-msg:hover .ch-msg-task { visibility: visible; }
    .ch-msg-task:hover { color: var(--brand-accent, #3f6ea8); }
    @media (hover: none) { .ch-msg-task { visibility: visible; opacity: .55; } }
    .ch-task-count { margin-left: 4px; background: var(--brand-accent, #3f6ea8); color: #fff; border-radius: 8px; padding: 0 5px; font-size: 11px; line-height: 16px; }

    /* Окна «Добавить бота» и «Задача» */
    .ch-modal-back { position: fixed; inset: 0; z-index: 1050; background: rgba(20, 30, 40, .35); display: flex; align-items: flex-start; justify-content: center; padding: 60px 16px; overflow-y: auto; }
    .ch-modal { background: #fff; border-radius: 10px; width: 500px; max-width: 100%; box-shadow: 0 10px 40px rgba(0,0,0,.2); }
    .ch-modal-head { padding: 14px 18px; border-bottom: 1px solid #e3e8eb; font-size: 16px; font-weight: 600; display: flex; justify-content: space-between; align-items: center; }
    .ch-modal-head button { border: 0; background: none; font-size: 24px; line-height: 1; color: #8a96a0; padding: 0; }
    .ch-modal-body { padding: 14px 18px 4px; }
    .ch-modal-body .help-block { font-size: 12px; }
    .ch-modal-foot { padding: 12px 18px; border-top: 1px solid #e3e8eb; display: flex; justify-content: flex-end; gap: 8px; }
    .ch-modal-error { color: #c9302c; margin-bottom: 10px; }
    .ch-tasklist { list-style: none; margin: 0 0 12px; padding: 0; }
    .ch-tasklist li { padding: 6px 0; border-bottom: 1px solid #edf1f3; font-size: 13px; }
    .ch-tasklist .ch-task-done a { text-decoration: line-through; color: #8a96a0; }
    .ch-tasklist .ch-task-meta { color: #8a96a0; font-size: 12px; }
    .ch-toast { position: fixed; left: 50%; bottom: 24px; transform: translateX(-50%); z-index: 1060; max-width: 90%; background: #2a3b47; color: #fff; padding: 10px 16px; border-radius: 8px; font-size: 13px; box-shadow: 0 4px 16px rgba(0,0,0,.2); }
    .ch-toast a { color: #cfe0f5; text-decoration: underline; }
    .ch-drop { position: absolute; inset: 0; background: rgba(63,110,168,.12); border: 2px dashed var(--brand-accent, #3f6ea8); display: flex; align-items: center; justify-content: center; font-size: 16px; color: #2f5586; z-index: 6; pointer-events: none; }

    @media (max-width: 767px) {
        .ch-side { flex-basis: 100%; max-width: none; border-right: 0; }
        .ch-pane { display: none; }
        .ch-app.ch-show-chat .ch-side { display: none; }
        .ch-app.ch-show-chat .ch-pane { display: flex; }
        .ch-back { display: block; }
        .ch-bubble { max-width: 86%; }
        .ch-photos img { max-width: 200px; max-height: 200px; }
        .ch-head-actions .ch-act-label { display: none; }
    }
</style>

<div class="ch-app" id="ch-app">
    <div class="ch-side">
        <div class="ch-side-head">
            <div class="ch-side-titlebar">
                <span class="ch-side-title">Мессенджеры</span>
                <span class="ch-side-btns">
                    <button type="button" class="ch-new" id="ch-new-chat" title="Написать первым — по @имени или номеру телефона" hidden>&#9998; Написать</button>
                    @if ($isAdmin)
                        <button type="button" class="ch-add" id="ch-add-bot" title="Подключить бота или личный аккаунт Telegram">+ Подключить</button>
                    @endif
                </span>
            </div>
            <div class="ch-sources" id="ch-sources" hidden></div>
            <input type="search" class="ch-search" id="ch-search" placeholder="Поиск по имени и тексту" autocomplete="off">
        </div>
        <div class="ch-list" id="ch-list">
            <div class="ch-list-empty">Загружаем чаты…</div>
        </div>
    </div>

    <div class="ch-pane" id="ch-pane">
        <div class="ch-placeholder" id="ch-placeholder">
            @if ($hasChannel)
                Выберите чат слева
            @elseif ($isAdmin)
                <span>Мессенджеры пока не подключены. Нажмите «+ Подключить» слева — бота или личный аккаунт Telegram.</span>
            @else
                Мессенджеры ещё не подключены или вам не открыт к ним доступ — обратитесь к администратору.
            @endif
        </div>

        <div class="ch-head" id="ch-head" hidden>
            <button type="button" class="ch-back" id="ch-back" title="К списку чатов">&#8592;</button>
            <div class="ch-ava" id="ch-head-ava"></div>
            <div class="ch-head-main">
                <div class="ch-head-name" id="ch-head-name"></div>
                <div class="ch-head-sub" id="ch-head-sub"></div>
            </div>
            <div class="ch-head-actions">
                <button type="button" class="btn btn-default btn-sm" id="ch-status" title="Закрыть чат"></button>
                @if ($chTasks)
                    <button type="button" class="btn btn-default btn-sm" id="ch-task" title="Поставить задачу по этому чату"><i class="glyphicon glyphicon-tasks"></i><span class="ch-act-label"> Задача</span><span class="ch-task-count" id="ch-task-count" hidden></span></button>
                @endif
                <a class="btn btn-default btn-sm" id="ch-card" href="#" title="Карточка диалога: назначение, история клиента, задачи"><i class="glyphicon glyphicon-list-alt"></i><span class="ch-act-label"> Карточка</span></a>
            </div>
        </div>

        <div class="ch-feed" id="ch-feed" hidden></div>

        <div class="ch-compose" id="ch-compose" hidden>
            <div class="ch-error" id="ch-error" hidden></div>
            <div class="ch-files" id="ch-files" hidden></div>
            <div class="ch-emoji" id="ch-emoji" hidden></div>
            <div class="ch-compose-row">
                <button type="button" class="ch-iconbtn" id="ch-emoji-btn" title="Смайлики">
                    <svg viewBox="0 0 24 24"><path d="M12 2a10 10 0 1 0 0 20 10 10 0 0 0 0-20zm0 18.2a8.2 8.2 0 1 1 0-16.4 8.2 8.2 0 0 1 0 16.4zM8.6 10.8a1.3 1.3 0 1 0 0-2.6 1.3 1.3 0 0 0 0 2.6zm6.8 0a1.3 1.3 0 1 0 0-2.6 1.3 1.3 0 0 0 0 2.6zM12 17.4c2.2 0 4.1-1.4 4.9-3.4H7.1c.8 2 2.7 3.4 4.9 3.4z"/></svg>
                </button>
                <button type="button" class="ch-iconbtn" id="ch-attach-btn" title="Прикрепить файл или фото">
                    <svg viewBox="0 0 24 24"><path d="M16.5 6.5v10a4.5 4.5 0 0 1-9 0V5.8a2.8 2.8 0 0 1 5.6 0v9.9a1.1 1.1 0 0 1-2.2 0V6.5H9.4v9.2a2.6 2.6 0 0 0 5.2 0V5.8a4.3 4.3 0 0 0-8.6 0v10.7a6 6 0 0 0 12 0v-10h-1.5z"/></svg>
                </button>
                <input type="file" id="ch-file-input" multiple hidden>
                <textarea class="ch-input" id="ch-input" rows="1" placeholder="Сообщение"></textarea>
                <button type="button" class="ch-send" id="ch-send" title="Отправить (Enter)" disabled>
                    <svg viewBox="0 0 24 24"><path d="M3.4 20.4 21 12 3.4 3.6 3.4 10l12.6 2-12.6 2z"/></svg>
                </button>
            </div>
        </div>
    </div>
</div>

<script {!! \Helper::cspNonceAttr() !!}>
(function () {
    var BASE = @json(url('/messengers'));
    var TASKS_URL = @json($chTasks ? route('taskboard.quick') : '');
    var IS_ADMIN = @json($isAdmin);
    var AUTO_ADD = @json((bool) request('add'));
    var HAS_CHANNEL = @json($hasChannel);
    var openId = @json($openId);

    var POLL_MS = 3000, POLL_HIDDEN_MS = 15000;
    var MAX_FILE = 20 * 1024 * 1024, MAX_FILES = 10;
    var EMOJI = ('😀 😃 😄 😁 😆 😅 😂 🤣 😊 🙂 😉 😍 🥰 😘 😋 😎 🤩 🤔 🤗 🤭 😐 😏 🙄 😬 😌 😔 😴 😷 🤒 😵 🥳 😇 '
        + '😢 😭 😤 😡 😱 😳 🥺 🙈 🙏 👍 👎 👌 ✌️ 🤝 👏 🙌 💪 👋 🤞 ✊ ☝️ 👀 '
        + '❤️ 🧡 💛 💚 💙 💜 🖤 💔 💯 ✨ 🔥 ⭐ 🎉 🎁 🌸 🌹 💐 ☀️ 🌈 ☕ 🍰 🎂 '
        + '✅ ❌ ❗ ❓ ⚡ 📌 📎 📅 ⏰ 📞 💬 📷 📝 📦 🚀 💡 🏆 💰').split(' ');

    var $ = function (id) { return document.getElementById(id); };
    var app = $('ch-app'), list = $('ch-list'), search = $('ch-search');
    var head = $('ch-head'), feed = $('ch-feed'), compose = $('ch-compose'), placeholder = $('ch-placeholder');
    var input = $('ch-input'), sendBtn = $('ch-send'), fileInput = $('ch-file-input');
    var filesBar = $('ch-files'), emojiPanel = $('ch-emoji'), emojiBtn = $('ch-emoji-btn'), errorBox = $('ch-error');
    var token = (document.querySelector('meta[name="csrf-token"]') || {}).content || '';

    var chats = [], current = null, accounts = [];
    var source = 'all';
    try { source = localStorage.getItem('ch-source') || 'all'; } catch (e) {}
    var lastId = null, since = null, rendered = {};
    var files = [], sending = false, pollTimer = null, pollSeq = 0;

    // ---------- Высота: лента занимает окно под меню, страница не прокручивается.
    // Подвал считаем вместе с отступами: у него нижний отступ 20px, и без него страница
    // была выше окна и прокручивалась. После расчёта сверяемся с тем, что вышло на деле,
    // и срезаем остаток, если что-то ещё добавило высоты.
    function fit() {
        var top = app.getBoundingClientRect().top + window.pageYOffset;
        var footer = document.querySelector('.footer');
        var below = 0;
        if (footer && footer.offsetParent) {
            var cs = window.getComputedStyle(footer);
            below = footer.offsetHeight + (parseFloat(cs.marginTop) || 0) + (parseFloat(cs.marginBottom) || 0);
        }
        var h = Math.max(360, Math.floor(window.innerHeight - top - below));
        app.style.height = h + 'px';
        var over = document.documentElement.scrollHeight - window.innerHeight;
        if (over > 0 && h - over >= 360) {
            app.style.height = (h - over) + 'px';
        }
    }
    window.addEventListener('resize', fit);
    fit();
    // Скрипт стоит внутри страницы, подвала под ним ещё нет — пересчитываем, когда
    // страница собрана целиком, и ещё раз, когда догрузились шрифты и картинки.
    document.addEventListener('DOMContentLoaded', fit);
    window.addEventListener('load', fit);

    // ---------- Мелочи
    function esc(s) {
        return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) {
            return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
        });
    }
    var COLORS = ['#3f6ea8', '#5b8a72', '#a8673f', '#7a5ba8', '#a83f5e', '#3f97a8', '#6d7a3f', '#8a6d1f'];
    function avatar(el, chat) {
        var parts = String(chat.name || '?').trim().split(/\s+/);
        el.textContent = ((parts[0] || '?')[0] + (parts[1] ? parts[1][0] : '')).toUpperCase();
        el.style.background = COLORS[chat.id % COLORS.length];
    }
    function sameDay(a, b) { return a.toDateString() === b.toDateString(); }
    function hhmm(d) { return ('0' + d.getHours()).slice(-2) + ':' + ('0' + d.getMinutes()).slice(-2); }
    var MONTHS = ['января', 'февраля', 'марта', 'апреля', 'мая', 'июня', 'июля', 'августа', 'сентября', 'октября', 'ноября', 'декабря'];
    function listTime(iso) {
        if (!iso) { return ''; }
        var d = new Date(iso), now = new Date(), y = new Date(); y.setDate(now.getDate() - 1);
        if (sameDay(d, now)) { return hhmm(d); }
        if (sameDay(d, y)) { return 'вчера'; }
        return ('0' + d.getDate()).slice(-2) + '.' + ('0' + (d.getMonth() + 1)).slice(-2)
            + (d.getFullYear() !== now.getFullYear() ? '.' + String(d.getFullYear()).slice(-2) : '');
    }
    function dayLabel(d) {
        var now = new Date(), y = new Date(); y.setDate(now.getDate() - 1);
        if (sameDay(d, now)) { return 'Сегодня'; }
        if (sameDay(d, y)) { return 'Вчера'; }
        return d.getDate() + ' ' + MONTHS[d.getMonth()] + (d.getFullYear() !== now.getFullYear() ? ' ' + d.getFullYear() : '');
    }
    function nearBottom() { return feed.scrollHeight - feed.scrollTop - feed.clientHeight < 120; }
    function toBottom() { feed.scrollTop = feed.scrollHeight; }

    // ---------- Список чатов
    function inSource(c) {
        if (source === 'all') { return true; }
        if (source.indexOf('a:') === 0) { return String(c.account) === source.slice(2); }
        if (source.indexOf('d:') === 0) {
            var acc = accountById(c.account);
            return !!acc && acc.driver === source.slice(2);
        }
        return true;
    }
    function accountById(id) {
        for (var i = 0; i < accounts.length; i++) {
            if (accounts[i].id === id) { return accounts[i]; }
        }
        return null;
    }
    function renderList() {
        var q = search.value.trim().toLowerCase();
        var shown = chats.filter(function (c) {
            return inSource(c) && (!q || (c.name + ' ' + c.preview).toLowerCase().indexOf(q) !== -1);
        });
        if (!shown.length) {
            list.innerHTML = '<div class="ch-list-empty">' + (q ? 'Ничего не найдено'
                : (source !== 'all' && chats.length ? 'У этого бота пока нет чатов'
                : (HAS_CHANNEL ? 'Сообщений пока нет. Как только клиент напишет в мессенджер, чат появится здесь.' : 'Ботов пока нет'))) + '</div>';
            return;
        }
        var html = '';
        shown.forEach(function (c) {
            html += '<div class="ch-item' + (c.id === openId ? ' ch-active' : '') + (c.closed ? ' ch-closed' : '') + '" data-id="' + c.id + '">'
                + '<div class="ch-ava" data-ava="' + c.id + '"></div>'
                + '<div class="ch-item-main">'
                + '<div class="ch-item-top"><span class="ch-item-name">' + esc(c.name) + '</span><span class="ch-item-time">' + esc(listTime(c.time)) + '</span></div>'
                + '<div class="ch-item-bottom"><span class="ch-item-preview">' + (c.mine ? '<span class="ch-you">Вы: </span>' : '') + esc(c.preview) + '</span>'
                + (c.waiting ? '<span class="ch-dot" title="Ждёт ответа"></span>' : '') + '</div>'
                + '<div class="ch-tag">' + esc(c.channel) + (c.bot ? ' · ' + esc(c.bot) : '') + (c.closed ? ' · закрыт' : '') + '</div>'
                + '</div></div>';
        });
        list.innerHTML = html;
        shown.forEach(function (c) {
            var el = list.querySelector('[data-ava="' + c.id + '"]');
            if (el) { avatar(el, c); }
        });
    }
    list.addEventListener('click', function (e) {
        var item = e.target.closest('.ch-item');
        if (item) { openChat(parseInt(item.getAttribute('data-id'), 10), true); }
    });
    search.addEventListener('input', renderList);

    // ---------- Открытый чат
    function renderHead() {
        if (!current) { return; }
        $('ch-head-name').textContent = current.name;
        $('ch-head-sub').textContent = current.channel + (current.bot ? ' · ' + current.bot : '')
            + (current.closed ? ' · чат закрыт' : (current.waiting ? ' · ждёт ответа' : ''));
        avatar($('ch-head-ava'), current);
        var st = $('ch-status');
        st.textContent = current.closed ? 'Открыть снова' : 'Закрыть';
        st.title = current.closed ? 'Вернуть чат в работу' : 'Вопрос решён — закрыть чат';
        $('ch-card').href = current.card;
    }

    function openChat(id, push) {
        if (!id) { return; }
        if (id !== openId) {
            openId = id;
            lastId = null; since = null; rendered = {};
            feed.innerHTML = '';
            errorBox.hidden = true;
        }
        current = chats.filter(function (c) { return c.id === id; })[0] || current;
        placeholder.hidden = true;
        head.hidden = false; feed.hidden = false; compose.hidden = false;
        app.classList.add('ch-show-chat');
        renderHead();
        renderList();
        if (push && window.history && history.pushState) {
            history.pushState({ chat: id }, '', BASE + '/' + id);
        }
        poll();
        loadTasks(id);
        if (window.matchMedia('(min-width: 768px)').matches) { input.focus(); }
    }
    function closeChat() {
        openId = null; current = null;
        app.classList.remove('ch-show-chat');
        head.hidden = true; feed.hidden = true; compose.hidden = true; placeholder.hidden = false;
        renderList();
    }
    $('ch-back').addEventListener('click', function () {
        closeChat();
        if (window.history && history.pushState) { history.pushState({}, '', BASE); }
    });
    window.addEventListener('popstate', function () {
        var m = location.pathname.match(/\/messengers\/(\d+)/);
        if (m) { openChat(parseInt(m[1], 10), false); } else { closeChat(); }
    });

    $('ch-status').addEventListener('click', function () {
        if (!current) { return; }
        var btn = this;
        btn.disabled = true;
        request('POST', BASE + '/' + current.id + '/status', toForm({ status: current.closed ? 'active' : 'closed' }))
            .then(function (r) {
                if (r.data && r.data.chat) { current = r.data.chat; mergeChat(current); renderHead(); renderList(); }
            })
            .catch(function (err) { showError(err); })
            .then(function () { btn.disabled = false; });
    });

    // ---------- Сообщения
    function bubble(m) {
        var wrap = document.createElement('div');
        wrap.className = 'ch-msg ch-' + m.dir;
        wrap.setAttribute('data-id', m.id);
        wrap.setAttribute('data-v', m.v || '');
        wrap.setAttribute('data-time', m.time || '');
        var b = document.createElement('div');
        b.className = 'ch-bubble';
        var html = '';
        if (m.dir === 'note') {
            html += '<div class="ch-author">Заметка для коллег' + (m.author ? ' · ' + esc(m.author) : '') + '</div>';
        } else if (m.dir === 'out' && m.author) {
            html += '<div class="ch-author">' + esc(m.author) + '</div>';
        }
        var photos = (m.files || []).filter(function (f) { return f.image; });
        var docs = (m.files || []).filter(function (f) { return !f.image; });
        if (photos.length) {
            html += '<div class="ch-photos">' + photos.map(function (f) {
                return '<img src="' + esc(f.url) + '" alt="' + esc(f.name) + '" loading="lazy" title="Нажмите, чтобы развернуть">';
            }).join('') + '</div>';
        }
        docs.forEach(function (f) {
            html += '<a class="ch-file" href="' + esc(f.url) + '" target="_blank" rel="noopener" download>'
                + '<span class="ch-file-ico"><i class="glyphicon glyphicon-file"></i></span>'
                + '<span><div class="ch-file-name">' + esc(f.name) + '</div><div class="ch-file-size">' + esc(f.size) + '</div></span></a>';
        });
        if (m.html) {
            html += '<div class="ch-text">' + m.html + '</div>';   // текст уже очищен ядром
        } else if (m.text) {
            html += '<div class="ch-text">' + esc(m.text).replace(/\n/g, '<br>') + '</div>';
        }
        html += '<div class="ch-meta">' + (m.time ? hhmm(new Date(m.time)) : '') + '</div>';
        b.innerHTML = html;
        b.querySelectorAll('.ch-text a').forEach(function (a) { a.target = '_blank'; a.rel = 'noopener'; });
        b.querySelectorAll('.ch-photos img').forEach(function (img) {
            img.addEventListener('load', function () { if (wrap._stick) { toBottom(); } });
        });
        wrap.appendChild(b);
        // Задача из конкретного сообщения: «клиент просит перезвонить в пятницу».
        if (TASKS_URL && m.id && m.dir !== 'note') {
            var t = document.createElement('button');
            t.type = 'button';
            t.className = 'ch-msg-task';
            t.title = 'Поставить задачу из этого сообщения';
            t.innerHTML = '<i class="glyphicon glyphicon-tasks"></i>';
            t.addEventListener('click', function () { openTask(m.id); });
            if (m.dir === 'out') { wrap.insertBefore(t, b); } else { wrap.appendChild(t); }
        }
        return wrap;
    }

    function addDayIfNeeded(m) {
        var d = m.time ? new Date(m.time) : new Date();
        var prev = feed.querySelectorAll('.ch-msg');
        var last = prev.length ? prev[prev.length - 1].getAttribute('data-time') : '';
        if (!last || !sameDay(new Date(last), d)) {
            var sep = document.createElement('div');
            sep.className = 'ch-day';
            sep.innerHTML = '<span>' + esc(dayLabel(d)) + '</span>';
            feed.appendChild(sep);
        }
    }

    function upsert(messages, forceBottom) {
        if (!messages || !messages.length) { return; }
        var stick = forceBottom || nearBottom() || lastId === null;
        messages.forEach(function (m) {
            var old = rendered[m.id];
            if (old) {
                if (old.getAttribute('data-v') !== (m.v || '')) {
                    var fresh = bubble(m);
                    fresh._stick = stick;
                    old.parentNode.replaceChild(fresh, old);
                    rendered[m.id] = fresh;
                }
            } else {
                addDayIfNeeded(m);
                var el = bubble(m);
                el._stick = stick;
                feed.appendChild(el);
                rendered[m.id] = el;
            }
            if (lastId === null || m.id > lastId) { lastId = m.id; }
        });
        if (stick) { toBottom(); }
    }

    // Фото разворачивается по месту — до ширины ленты и высоты окна, без затемнения.
    feed.addEventListener('click', function (e) {
        if (e.target.tagName === 'IMG' && e.target.closest('.ch-photos')) {
            e.target.classList.toggle('ch-open');
            var bubbleEl = e.target.closest('.ch-bubble');
            bubbleEl.classList.toggle('ch-wide', !!bubbleEl.querySelector('img.ch-open'));
        }
    });

    // ---------- Опрос сервера
    function mergeChat(c) {
        for (var i = 0; i < chats.length; i++) {
            if (chats[i].id === c.id) { chats[i] = c; return; }
        }
    }
    function setBadge(n) {
        var badge = document.getElementById('ch-menu-badge');
        if (badge) { badge.textContent = n; badge.hidden = !n; }
    }

    function poll() {
        clearTimeout(pollTimer);
        var seq = ++pollSeq, chatId = openId;
        var url = BASE + '/poll?open=' + (chatId || '')
            + (chatId && lastId !== null ? '&after=' + lastId : '')
            + (chatId && since ? '&since=' + encodeURIComponent(since) : '');
        request('GET', url).then(function (r) {
            if (seq !== pollSeq) { return; }   // пока ждали, открыли другой чат
            var d = r.data || {};
            chats = d.chats || [];
            accounts = d.accounts || [];
            renderSources();
            setBadge(d.waiting || 0);
            if (chatId && d.chat) { current = d.chat; renderHead(); }
            renderList();
            if (chatId && d.messages) {
                if (lastId === null && !d.messages.length) {
                    feed.innerHTML = '<div class="ch-placeholder">Сообщений нет</div>';
                } else if (lastId === null) {
                    feed.innerHTML = '';
                }
                upsert(d.messages, false);
                since = d.now;
            } else if (chatId && !d.chat) {
                feed.innerHTML = '<div class="ch-placeholder">Чат не найден или нет доступа</div>';
                compose.hidden = true;
            }
        }).catch(function () {
            // Сеть моргнула — следующий опрос всё догонит.
        }).then(function () {
            if (seq === pollSeq) {
                pollTimer = setTimeout(poll, document.hidden ? POLL_HIDDEN_MS : POLL_MS);
            }
        });
    }
    document.addEventListener('visibilitychange', function () { if (!document.hidden) { poll(); } });

    function request(method, url, body) {
        var headers = { 'X-Requested-With': 'XMLHttpRequest', 'Accept': 'application/json' };
        if (method !== 'GET') { headers['X-CSRF-TOKEN'] = token; }
        return fetch(url, { method: method, body: body, headers: headers, credentials: 'same-origin' })
            .then(function (res) {
                return res.json().catch(function () { return {}; }).then(function (data) {
                    if (!res.ok) {
                        var msg = data.error || data.message || '';
                        if (data.errors) {
                            var k = Object.keys(data.errors)[0];
                            msg = (data.errors[k] || [])[0] || msg;
                        }
                        if (res.status === 419) { msg = 'Сессия устарела — обновите страницу.'; }
                        if (res.status === 413) { msg = 'Файл слишком большой.'; }
                        var err = new Error(msg || ('Ошибка ' + res.status));
                        err.status = res.status;
                        throw err;
                    }
                    return { data: data };
                });
            });
    }
    function toForm(obj) {
        var f = new FormData();
        Object.keys(obj).forEach(function (k) { f.append(k, obj[k]); });
        return f;
    }
    function showError(err) {
        errorBox.textContent = (err && err.message) || 'Не получилось — попробуйте ещё раз';
        errorBox.hidden = false;
    }

    // ---------- Поле ввода
    function autosize() {
        input.style.height = 'auto';
        input.style.height = Math.min(140, input.scrollHeight + 2) + 'px';
    }
    function refreshSend() {
        sendBtn.disabled = sending || (!input.value.trim() && !files.length);
    }
    input.addEventListener('input', function () { autosize(); refreshSend(); errorBox.hidden = true; });
    input.addEventListener('keydown', function (e) {
        if (e.key === 'Enter' && !e.shiftKey && !e.ctrlKey && !e.altKey && !e.isComposing) {
            e.preventDefault();
            send();
        }
    });
    sendBtn.addEventListener('click', send);

    function renderFiles() {
        filesBar.innerHTML = '';
        filesBar.hidden = !files.length;
        files.forEach(function (f, i) {
            var chip = document.createElement('div');
            chip.className = 'ch-chip';
            if (f.type.indexOf('image/') === 0) {
                var img = document.createElement('img');
                // Через FileReader, а не ссылку blob: такая ссылка открывается не во всех браузерах.
                var reader = new FileReader();
                reader.onload = function () { img.src = reader.result; };
                reader.readAsDataURL(f);
                chip.appendChild(img);
            } else {
                var ico = document.createElement('i');
                ico.className = 'glyphicon glyphicon-file';
                chip.appendChild(ico);
            }
            var name = document.createElement('span');
            name.textContent = f.name;
            chip.appendChild(name);
            var rm = document.createElement('button');
            rm.type = 'button';
            rm.title = 'Убрать';
            rm.innerHTML = '&times;';
            rm.addEventListener('click', function () { files.splice(i, 1); renderFiles(); refreshSend(); });
            chip.appendChild(rm);
            filesBar.appendChild(chip);
        });
    }
    function addFiles(list) {
        errorBox.hidden = true;
        Array.prototype.forEach.call(list || [], function (f) {
            if (files.length >= MAX_FILES) {
                showError('Не больше ' + MAX_FILES + ' файлов за раз.');
                return;
            }
            if (f.size > MAX_FILE) {
                showError('«' + f.name + '» больше 20 МБ — мессенджер его не примет.');
                return;
            }
            files.push(f);
        });
        renderFiles();
        refreshSend();
        input.focus();
    }
    $('ch-attach-btn').addEventListener('click', function () { fileInput.click(); });
    fileInput.addEventListener('change', function () { addFiles(fileInput.files); fileInput.value = ''; });

    // Вставка снимка экрана из буфера — как в мессенджерах.
    input.addEventListener('paste', function (e) {
        var items = (e.clipboardData && e.clipboardData.files) || [];
        if (items.length) {
            e.preventDefault();
            addFiles(items);
        }
    });

    // Перетаскивание файлов на переписку.
    var pane = $('ch-pane'), dropMark = null, dragDepth = 0;
    pane.addEventListener('dragenter', function (e) {
        if (!openId || !e.dataTransfer || Array.prototype.indexOf.call(e.dataTransfer.types || [], 'Files') === -1) { return; }
        e.preventDefault();
        dragDepth++;
        if (!dropMark) {
            dropMark = document.createElement('div');
            dropMark.className = 'ch-drop';
            dropMark.textContent = 'Отпустите, чтобы прикрепить';
            pane.appendChild(dropMark);
        }
    });
    pane.addEventListener('dragover', function (e) { if (dropMark) { e.preventDefault(); } });
    pane.addEventListener('dragleave', function () {
        if (dropMark && --dragDepth <= 0) { dropMark.remove(); dropMark = null; dragDepth = 0; }
    });
    pane.addEventListener('drop', function (e) {
        if (!dropMark) { return; }
        e.preventDefault();
        dropMark.remove(); dropMark = null; dragDepth = 0;
        addFiles(e.dataTransfer.files);
    });

    // Смайлики: панель остаётся открытой, пока выбираете несколько подряд.
    emojiPanel.innerHTML = EMOJI.filter(Boolean).map(function (em) {
        return '<button type="button">' + em + '</button>';
    }).join('');
    emojiBtn.addEventListener('click', function (e) {
        e.stopPropagation();
        emojiPanel.hidden = !emojiPanel.hidden;
        emojiBtn.classList.toggle('ch-on', !emojiPanel.hidden);
    });
    emojiPanel.addEventListener('click', function (e) {
        e.stopPropagation();
        if (e.target.tagName !== 'BUTTON') { return; }
        var em = e.target.textContent;
        var s = input.selectionStart, end = input.selectionEnd;
        if (typeof s !== 'number') { s = end = input.value.length; }
        input.value = input.value.slice(0, s) + em + input.value.slice(end);
        input.selectionStart = input.selectionEnd = s + em.length;
        input.focus();
        autosize(); refreshSend();
    });
    document.addEventListener('click', function (e) {
        if (!emojiPanel.hidden && !emojiPanel.contains(e.target)) {
            emojiPanel.hidden = true;
            emojiBtn.classList.remove('ch-on');
        }
    });
    document.addEventListener('keydown', function (e) {
        if (e.key === 'Escape' && !emojiPanel.hidden) { emojiPanel.hidden = true; emojiBtn.classList.remove('ch-on'); }
    });

    // ---------- Отправка
    function send() {
        if (sending || !openId) { return; }
        var text = input.value.replace(/^\s+|\s+$/g, '');
        if (!text && !files.length) { return; }
        var chatId = openId, sentFiles = files.slice();

        var form = new FormData();
        form.append('text', text);
        sentFiles.forEach(function (f) { form.append('files[]', f, f.name); });

        // Сообщение сразу появляется в ленте, как в мессенджере, а поле очищается.
        var temp = bubble({
            id: 0, dir: 'out', author: '', text: text, time: new Date().toISOString(),
            files: sentFiles.map(function (f) { return { name: f.name, image: false, size: '' }; })
        });
        temp.classList.add('ch-pending');
        var emptyNote = feed.querySelector(':scope > .ch-placeholder');
        if (emptyNote) { emptyNote.remove(); }
        feed.appendChild(temp);
        toBottom();

        input.value = ''; files = []; renderFiles(); autosize();
        sending = true; refreshSend(); errorBox.hidden = true;
        emojiPanel.hidden = true; emojiBtn.classList.remove('ch-on');

        request('POST', BASE + '/' + chatId + '/send', form).then(function (r) {
            temp.remove();
            if (chatId !== openId) { return; }
            var d = r.data || {};
            upsert(d.messages || [], true);
            if (!d.delivered && d.messages && d.messages.length) {
                var mine = rendered[d.messages[0].id];
                if (mine) {
                    var fail = document.createElement('div');
                    fail.className = 'ch-failed';
                    fail.textContent = 'Не доставлено' + (d.error ? ': ' + d.error : '');
                    mine.querySelector('.ch-bubble').appendChild(fail);
                }
            }
            poll();
        }).catch(function (err) {
            // Не сохранилось — возвращаем текст и файлы в поле, чтобы ничего не набирать заново.
            temp.remove();
            if (chatId === openId) {
                if (!input.value) { input.value = text; }
                files = sentFiles.concat(files);
                renderFiles(); autosize();
                showError(err);
            }
        }).then(function () {
            sending = false; refreshSend();
        });
    }

    // ---------- Выбор бота и мессенджера
    var ICONS = {
        telegram: '<svg viewBox="0 0 24 24"><path d="M21.9 4.3 18.7 19.4c-.2 1-.9 1.3-1.8.8l-4.9-3.6-2.4 2.3c-.3.3-.5.5-1 .5l.3-5 9.2-8.3c.4-.4-.1-.6-.6-.2L6.2 13.1 1.3 11.6c-1-.3-1.1-1 .2-1.5L20.6 2.8c.9-.3 1.6.2 1.3 1.5z"/></svg>',
        // Личный аккаунт — человек, а не самолётик бота: видно, от чьего имени ответ.
        tguser: '<svg viewBox="0 0 24 24"><path d="M12 12a4.5 4.5 0 1 0 0-9 4.5 4.5 0 0 0 0 9zm0 2.2c-3.6 0-8 1.8-8 4.6V21h16v-2.2c0-2.8-4.4-4.6-8-4.6z"/></svg>'
    };
    var CHAT_ICON = '<svg viewBox="0 0 24 24"><path d="M4 3h16a2 2 0 0 1 2 2v11a2 2 0 0 1-2 2H8l-4 4V5a2 2 0 0 1 2-2z"/></svg>';

    function renderSources() {
        var box = $('ch-sources');
        if (!accounts.length) { box.hidden = true; return; }
        // Выбранного бота могли отключить от сотрудника — тогда показываем всех.
        if (source.indexOf('a:') === 0 && !accountById(parseInt(source.slice(2), 10))) { source = 'all'; }
        var drivers = {};
        accounts.forEach(function (a) { drivers[a.driver] = drivers[a.driver] || { title: a.channel, waiting: 0, n: 0 }; drivers[a.driver].waiting += a.waiting; drivers[a.driver].n++; });
        var total = accounts.reduce(function (n, a) { return n + a.waiting; }, 0);
        var chip = function (key, icon, name, waiting, extra, title) {
            return '<button type="button" class="ch-src' + (source === key ? ' ch-on' : '') + (extra || '') + '" data-src="' + esc(key) + '" title="' + esc(title || name) + '">'
                + (icon || '') + '<span class="ch-src-name">' + esc(name) + '</span>'
                + (waiting ? '<span class="ch-src-count">' + waiting + '</span>' : '') + '</button>';
        };
        var html = chip('all', '', 'Все', total, '', 'Все боты и мессенджеры');
        var driverKeys = Object.keys(drivers);
        // Мессенджер целиком — когда их несколько и у мессенджера больше одного бота.
        if (driverKeys.length > 1) {
            driverKeys.forEach(function (k) {
                if (drivers[k].n > 1) { html += chip('d:' + k, ICONS[k] || CHAT_ICON, drivers[k].title, drivers[k].waiting, '', 'Все боты ' + drivers[k].title); }
            });
        }
        accounts.forEach(function (a) {
            html += chip('a:' + a.id, ICONS[a.driver] || CHAT_ICON, a.name, a.waiting, a.active ? '' : ' ch-off',
                a.channel + ' · ' + a.name + (a.active ? '' : ' (отключён — сообщения не приходят)'));
        });
        box.innerHTML = html;
        box.hidden = false;
        HAS_CHANNEL = true;
        $('ch-new-chat').hidden = !startAccounts().length;
        // Первого бота добавили только что — подсказка «ботов пока нет» больше не нужна.
        if (!openId) { placeholder.textContent = 'Выберите чат слева'; }
    }
    $('ch-sources').addEventListener('click', function (e) {
        var b = e.target.closest('.ch-src');
        if (!b) { return; }
        source = b.getAttribute('data-src');
        try { localStorage.setItem('ch-source', source); } catch (err) {}
        renderSources();
        renderList();
    });

    // ---------- Окна
    function toast(html) {
        var old = document.querySelector('.ch-toast');
        if (old) { old.remove(); }
        var t = document.createElement('div');
        t.className = 'ch-toast';
        t.innerHTML = html;
        document.body.appendChild(t);
        setTimeout(function () { t.remove(); }, 6000);
    }

    function modal(title, bodyHtml, okLabel, onOk) {
        var back = document.createElement('div');
        back.className = 'ch-modal-back';
        back.innerHTML = '<div class="ch-modal" role="dialog" aria-label="' + esc(title) + '">'
            + '<div class="ch-modal-head"><span>' + esc(title) + '</span><button type="button" data-close title="Закрыть">&times;</button></div>'
            + '<form class="ch-modal-form"><div class="ch-modal-body"><div class="ch-modal-error" hidden></div>' + bodyHtml + '</div>'
            + '<div class="ch-modal-foot"><button type="button" class="btn btn-default" data-close>Отмена</button>'
            + '<button type="submit" class="btn btn-primary">' + esc(okLabel) + '</button></div></form></div>';
        var close = function () { back.remove(); document.removeEventListener('keydown', onKey); };
        var onKey = function (e) { if (e.key === 'Escape') { close(); } };
        document.addEventListener('keydown', onKey);
        back.addEventListener('click', function (e) {
            if (e.target === back || e.target.hasAttribute('data-close')) { close(); }
        });
        var form = back.querySelector('form');
        var okBtn = back.querySelector('button[type="submit"]');
        var errEl = back.querySelector('.ch-modal-error');
        var api = {
            el: back, form: form, close: close,
            error: function (msg) { errEl.textContent = msg; errEl.hidden = !msg; },
            busy: function (on, label) { okBtn.disabled = on; okBtn.textContent = on ? (label || 'Сохраняем…') : okLabel; },
            okLabel: function (label) { okLabel = label; okBtn.textContent = label; }
        };
        form.addEventListener('submit', function (e) { e.preventDefault(); api.error(''); onOk(api); });
        document.body.appendChild(back);
        var first = back.querySelector('input:not([type=hidden]):not([type=checkbox]), select, textarea');
        if (first) { first.focus(); }
        return api;
    }

    // ---------- Добавить бота или аккаунт
    function fieldHtml(f) {
        var name = 'fields[' + f.name + ']';
        if (f.type === 'checkbox') {
            return '<div class="checkbox" data-field="' + esc(f.name) + '"><label><input type="checkbox" name="' + esc(name) + '" value="1"> ' + esc(f.label) + '</label>'
                + (f.help ? '<p class="help-block">' + esc(f.help) + '</p>' : '') + '</div>';
        }
        return '<div class="form-group" data-field="' + esc(f.name) + '"><label>' + esc(f.label) + '</label>'
            + '<input class="form-control" name="' + esc(name) + '" type="' + (f.secret ? 'password' : 'text') + '"'
            + ' autocomplete="' + esc(f.autocomplete || (f.secret ? 'new-password' : 'off')) + '" placeholder="' + esc(f.placeholder || '') + '" required>'
            + (f.help ? '<p class="help-block">' + esc(f.help) + '</p>' : '') + '</div>';
    }
    function fieldsHtml(driver) {
        return (driver.intro ? '<div class="ch-modal-intro">' + esc(driver.intro) + '</div>' : '')
            + (driver.fields || []).map(fieldHtml).join('');
    }

    /**
     * Следующий шаг подключения (код из Telegram, облачный пароль): прежние поля остаются
     * в форме скрытыми — следующая отправка несёт и их, и новые.
     */
    function nextStep(api, step) {
        var box = api.form.querySelector('[data-fields]');
        Array.prototype.forEach.call(box.children, function (el) { el.style.display = 'none'; });
        var sel = api.form.querySelector('select[name="driver"]');
        if (sel) { sel.closest('.form-group').style.display = 'none'; }
        var forAll = api.form.querySelector('[data-for-all]');
        if (forAll) { forAll.style.display = 'none'; }
        var added = null;
        (step.fields || []).forEach(function (f) {
            var old = box.querySelector('[data-field="' + f.name + '"]');
            if (old) { old.remove(); }
            box.insertAdjacentHTML('beforeend', fieldHtml(f));
            added = added || box.lastElementChild;
        });
        Object.keys(step.keep || {}).forEach(function (k) {
            var name = 'fields[' + k + ']';
            var input = box.querySelector('input[type="hidden"][name="' + name + '"]');
            if (!input) {
                input = document.createElement('input');
                input.type = 'hidden'; input.name = name;
                box.appendChild(input);
            }
            input.value = step.keep[k];
        });
        var info = api.form.querySelector('.ch-modal-info');
        if (!info) {
            info = document.createElement('div');
            info.className = 'ch-modal-info';
            box.parentNode.insertBefore(info, box);
        }
        info.textContent = step.message || '';
        api.okLabel('Продолжить');
        var first = added ? added.querySelector('input') : null;
        if (first) { first.focus(); }
    }

    function openAddBot() {
        if (!IS_ADMIN) { return; }
        request('GET', BASE + '/accounts/drivers').then(function (r) {
            var drivers = (r.data && r.data.drivers) || [];
            if (!drivers.length) {
                toast('Не установлен ни один мессенджер — нужен модуль-драйвер.');
                return;
            }
            var pick = drivers.length > 1
                ? '<div class="form-group"><label>Мессенджер</label><select class="form-control" name="driver">'
                    + drivers.map(function (d) { return '<option value="' + esc(d.key) + '">' + esc(d.title) + '</option>'; }).join('')
                    + '</select></div>'
                : '<input type="hidden" name="driver" value="' + esc(drivers[0].key) + '">';
            var body = pick + '<div data-fields>' + fieldsHtml(drivers[0]) + '</div>'
                + '<div class="checkbox" data-for-all><label><input type="checkbox" name="for_all" value="1"' + (drivers[0].private ? '' : ' checked') + '> Чаты видят все сотрудники</label>'
                + '<p class="help-block">Без галочки — только вы и администраторы. Доступ можно поменять потом в «Настройки → Каналы».</p></div>';
            var m = modal('Подключить мессенджер', body, 'Подключить', function (api) {
                api.busy(true, 'Проверяем…');
                request('POST', BASE + '/accounts', new FormData(api.form)).then(function (res) {
                    if (res.data.step) {
                        api.busy(false);
                        nextStep(api, res.data);
                        return;
                    }
                    api.close();
                    var acc = res.data.account;
                    if (acc) {
                        source = 'a:' + acc.id;
                        try { localStorage.setItem('ch-source', source); } catch (err) {}
                    }
                    toast(esc(res.data.message || 'Бот подключён'));
                    poll();
                }).catch(function (err) {
                    api.busy(false);
                    api.error(err.message);
                });
            });
            var sel = m.form.querySelector('select[name="driver"]');
            if (sel) {
                sel.addEventListener('change', function () {
                    var d = drivers.filter(function (x) { return x.key === sel.value; })[0];
                    m.form.querySelector('[data-fields]').innerHTML = fieldsHtml(d);
                    m.form.querySelector('input[name="for_all"]').checked = !d.private;
                });
            }
        }).catch(function (err) { toast(esc(err.message)); });
    }
    if ($('ch-add-bot')) { $('ch-add-bot').addEventListener('click', openAddBot); }

    // ---------- Написать первым (личный аккаунт: бот этого не умеет)
    function startAccounts() {
        return accounts.filter(function (a) { return a.start && a.active; });
    }
    function openNewChat() {
        var list = startAccounts();
        if (!list.length) { return; }
        var preferred = source.indexOf('a:') === 0 ? parseInt(source.slice(2), 10) : 0;
        var body = (list.length > 1
                ? '<div class="form-group"><label>От кого</label><select class="form-control" name="account_id">'
                    + list.map(function (a) { return '<option value="' + a.id + '"' + (a.id === preferred ? ' selected' : '') + '>' + esc(a.name) + '</option>'; }).join('')
                    + '</select></div>'
                : '<input type="hidden" name="account_id" value="' + list[0].id + '"><p class="ch-modal-intro">От имени ' + esc(list[0].name) + '</p>')
            + '<div class="form-group"><label>Кому</label><input class="form-control" name="to" required autocomplete="off" placeholder="@ivan, t.me/ivan или +7 999 123-45-67">'
            + '<p class="help-block">По номеру человек находится, только если его настройки Telegram это разрешают.</p></div>'
            + '<div class="form-group"><label>Сообщение</label><textarea class="form-control" name="text" rows="4" required maxlength="4000"></textarea></div>';
        modal('Написать первым', body, 'Отправить', function (api) {
            api.busy(true, 'Ищем человека…');
            request('POST', BASE + '/start', new FormData(api.form)).then(function (res) {
                api.close();
                if (!res.data.delivered) {
                    toast(esc('Чат создан, но сообщение не ушло: ' + (res.data.error || 'неизвестная причина')));
                }
                openChat(res.data.id, true);
            }).catch(function (err) {
                api.busy(false);
                api.error(err.message);
            });
        });
    }
    $('ch-new-chat').addEventListener('click', openNewChat);

    // ---------- Задачи из чата
    function setTaskCount(tasks) {
        var el = $('ch-task-count');
        if (!el) { return; }
        var open = (tasks || []).filter(function (t) { return !t.done; }).length;
        el.textContent = open;
        el.hidden = !open;
        $('ch-task').title = open ? 'Открытых задач по чату: ' + open + '. Поставить ещё одну' : 'Поставить задачу по этому чату';
    }
    function loadTasks(chatId) {
        setTaskCount([]);
        if (!TASKS_URL) { return; }
        request('GET', TASKS_URL + '?conversation_id=' + chatId).then(function (r) {
            if (chatId === openId) { setTaskCount(r.data.tasks); }
        }).catch(function () {});
    }

    function openTask(threadId) {
        if (!TASKS_URL || !current) { return; }
        var chatId = current.id;
        request('GET', TASKS_URL + '?conversation_id=' + chatId + (threadId ? '&thread_id=' + threadId : '')).then(function (r) {
            var d = r.data || {};
            var existing = (d.tasks || []).length
                ? '<div class="form-group"><label>Уже поставлено по этому чату</label><ul class="ch-tasklist">'
                    + d.tasks.map(function (t) {
                        return '<li class="' + (t.done ? 'ch-task-done' : '') + '"><a href="' + esc(t.url) + '" target="_blank" rel="noopener">' + esc(t.title) + '</a>'
                            + '<div class="ch-task-meta">' + esc(t.column) + (t.assignee ? ' · ' + esc(t.assignee) : '') + (t.due ? ' · до ' + esc(t.due) : '') + '</div></li>';
                    }).join('') + '</ul></div>'
                : '';
            var columns = (d.columns || []).map(function (c, i) {
                return '<option value="' + c.id + '"' + (i === 0 ? ' selected' : '') + '>' + esc(c.name) + '</option>';
            }).join('');
            var users = '<option value="">— без ответственного —</option>' + (d.users || []).map(function (u) {
                return '<option value="' + u.id + '"' + (u.id === d.me ? ' selected' : '') + '>' + esc(u.name) + '</option>';
            }).join('');
            var draft = d.draft || {};
            var body = existing
                + '<input type="hidden" name="conversation_id" value="' + chatId + '">'
                + '<div class="form-group"><label>Что сделать</label><input class="form-control" name="title" maxlength="255" required value="' + esc(draft.title) + '"></div>'
                + '<div class="form-group"><label>Подробности</label><textarea class="form-control" name="description" rows="4" maxlength="5000">' + esc(draft.description) + '</textarea></div>'
                + '<div class="row">'
                + '<div class="col-sm-4 form-group"><label>Этап</label><select class="form-control" name="column_id">' + columns + '</select></div>'
                + '<div class="col-sm-4 form-group"><label>Ответственный</label><select class="form-control" name="assignee_id">' + users + '</select></div>'
                + '<div class="col-sm-4 form-group"><label>Срок</label><input class="form-control" type="date" name="due_date"></div>'
                + '</div>';
            modal(threadId ? 'Задача из сообщения' : 'Задача по чату', body, 'Поставить задачу', function (api) {
                api.busy(true);
                request('POST', TASKS_URL, new FormData(api.form)).then(function (res) {
                    api.close();
                    if (chatId === openId) { setTaskCount(res.data.tasks); }
                    toast('Задача поставлена · <a href="' + esc(d.board) + '">Открыть доску задач</a>');
                }).catch(function (err) {
                    api.busy(false);
                    api.error(err.message);
                });
            });
        }).catch(function (err) { showError(err); });
    }
    if ($('ch-task')) { $('ch-task').addEventListener('click', function () { openTask(null); }); }

    // ---------- Старт
    if (AUTO_ADD) { openAddBot(); }
    if (openId) {
        openChat(openId, false);
    } else {
        poll();
    }
})();
</script>
@endsection
