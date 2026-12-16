<section class="staff-chat" aria-labelledby="chat-title" data-staff-chat
    data-endpoint="<?=access_h(access_url('staff-chat.php'))?>"
    data-actor="<?=(int)$user['id']?>" data-csrf="<?=access_h(access_csrf())?>">
    <header class="chat-heading">
        <svg aria-hidden="true" width="44" height="44" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round">
            <circle cx="9" cy="8" r="3.5"/>
            <path d="M2 20v-1a5 5 0 0 1 5-5h4a5 5 0 0 1 5 5v1M16 5a3.5 3.5 0 0 1 0 6.5M18 14a5 5 0 0 1 4 5v1"/>
        </svg>
        <div>
            <h1 id="chat-title">Staff Chat</h1>
            <p>Everyone on staff can read this chat.</p>
        </div>
    </header>
    <div class="chat-thread">
        <div id="chat-feed" tabindex="0" role="region" aria-label="Conversation history">
            <button type="button" id="chat-older" hidden>Show Older Messages</button>
            <div id="chat-messages" role="log" aria-label="Staff messages" aria-live="off" aria-relevant="additions"></div>
            <div id="chat-empty" hidden>
                <svg aria-hidden="true" width="68" height="68" viewBox="0 0 64 64" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round">
                    <path fill="var(--sneat-tint)" d="M25 35a8 8 0 0 0 8 9h10l10 8v-9a7 7 0 0 0 6-7V22a7 7 0 0 0-7-7H32"/>
                    <path fill="white" d="M5 13a8 8 0 0 1 8-8h21a8 8 0 0 1 8 8v15a8 8 0 0 1-8 8H23l-11 9v-9a8 8 0 0 1-7-8Z"/>
                    <path d="M15 17h17M15 24h11"/>
                </svg>
                <strong>Start the conversation</strong>
                <p>Share a quick update with the team.</p>
            </div>
        </div>
        <button type="button" id="chat-latest" hidden>Jump to Latest ↓</button>
    </div>
    <div class="chat-notice">
        <noscript>Turn on JavaScript to use Staff Chat.</noscript>
        <span id="chat-status" role="status" aria-atomic="true"></span>
        <button type="button" id="chat-retry" hidden>Try Again</button>
        <a id="chat-reopen" href="<?=access_h(access_url('staff-chat.php'))?>" hidden>Reopen Staff Chat</a>
    </div>
    <form class="chat-composer" method="post" autocomplete="off">
        <div class="chat-controls">
            <textarea rows="1" id="chat-draft" dir="auto" placeholder="Message all staff" aria-label="Message all staff"
                aria-describedby="chat-privacy chat-count" aria-keyshortcuts="Control+Enter Meta+Enter" disabled></textarea>
            <button type="submit" id="chat-send" disabled>
                <span>Send</span>
                <svg aria-hidden="true" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                    <path d="m3 10 18-7-7 18-3-8-8-3Zm8 3L21 3"/>
                </svg>
            </button>
        </div>
        <div class="chat-guide">
            <span id="chat-privacy">Keep guest, payment and HR details private.</span>
            <span id="chat-count">0 / 2,000</span>
        </div>
    </form>
</section>
