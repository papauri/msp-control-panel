<?php
/**
 * Engagement agents:
 *  - Polisher: tailors a proposal to one client, then a sceptical-buyer review pass tightens it ("pitch perfect").
 *  - Inbox + Reply agent: reads replies from businesses you have contacted, classifies them and drafts (or, if you allow it, sends) the answer.
 * Replies are only ever read from people you have already written to. Anything unclear goes to you.
 */
require_once __DIR__ . '/agents.php';
require_once __DIR__ . '/director.php';
require_once __DIR__ . '/bounces.php'; // every bounce read, tied to its lead and triaged (the Contact Finder's desk)

/* ---------------- Polisher ---------------- */

/**
 * Returns ['cover_hook','intro','pain_points'=>[{pain,cost,fix}],'personal_note','email_subject','email_body'].
 * $line is the (already line-specific) template wording for this package; $lead may be null for a client typed in by hand.
 */
function pm_agent_polish(array $p, array $line, array $package, ?array $lead, bool $review = false): array
{
    $facts = [
        'business' => $p['business'], 'contact' => $p['contact'], 'location' => $p['address'],
        'evidence' => $lead ? array_slice($lead['evidence'] ?? [], 0, 5) : [],
        'research' => $lead ? pm_research_brief($lead) : [],
        'unverified_possible_needs_never_state_as_fact' => $lead ? array_slice($lead['need_signals'] ?? [], 0, 3) : [],
        'notes' => $lead ? array_map(fn($n) => $n['text'], array_slice($lead['notes'] ?? [], -4)) : [],
        'their_replies' => $lead ? array_values(array_map(fn($t) => mb_substr($t['text'], 0, 300), array_filter($lead['thread'] ?? [], fn($t) => $t['dir'] === 'in'))) : [],
        'what_they_asked_for' => $p['personal_note'] ?? '',
    ];
    $base = ['package' => $package['name'] ?? '', 'suited_to' => $package['suited'] ?? '',
        'pain_points' => array_map(fn($x) => ['pain' => $x['pain'], 'fix' => $x['fix']], array_slice($line['pain_points'] ?? [], 0, 8)),
        'benefits' => array_map(fn($b) => $b[0], array_slice($line['benefits'] ?? [], 0, 6))];
    $system = pm_agents_company_brief('tiny') . "\nYou are the Proposal Writer. Write a SHORT proposal that proves we understand this one business, then shows what it GAINS. A proposal that could go to any other business is a failure.\n"
        . "what_we_know: 2-4 short statements of what the business does, taken from 'evidence' only. "
        . "pain_points: exactly 3, each tied to one fact about THE BUSINESS quoted from 'evidence' (never a fact about us): fact, pain (under 12 words, specific), cost (one sentence under 25 words: what it costs THEM, plain words, no invented figures), fix (one sentence under 20 words: what we do). "
        . "gains: exactly 3 outcomes they will see, each under 14 words, concrete and in their terms (e.g. 'Every charge on the guest bill before check-out'). "
        . "cover_hook: one specific sentence about them. intro: one sentence. personal_note: two sentences showing we looked at their business, no flattery. "
        . "Never invent facts, numbers, prices, customers or guarantees; never state how they work today unless evidence says so (use 'when...' wording). Pick from the base pain points and rewrite for them. "
        . "email: " . PM_EMAIL_CRAFT_SHORT . " Placeholders you may use: {contact} {business} {sign_step} {signature}"
        . (($package['type'] ?? '') === 'onboarding' ? ' {fee_line}' : '') . ". If the contact name is empty open with \"Hello,\". {sign_step} is a full sentence on its own line. " . PM_AGENT_RULES;
    $user = "Facts:\n" . json_encode($facts, JSON_UNESCAPED_UNICODE) . "\nBase wording:\n" . json_encode($base, JSON_UNESCAPED_UNICODE)
        . "\nJSON: {\"what_we_know\":[],\"cover_hook\",\"intro\",\"pain_points\":[{\"fact\",\"pain\",\"cost\",\"fix\"}],\"gains\":[],\"personal_note\",\"email_subject\",\"email_body\"}";
    $draft = pm_agent_json(pm_claude($system, $user, false, 2200, 'write'));
    if (!is_array($draft) || empty($draft['pain_points'])) {
        throw new RuntimeException('The AI did not return a usable proposal. Try again.');
    }
    $draft['email_subject'] = pm_subject_tidy((string)($draft['email_subject'] ?? ''), (array)$lead);
    foreach (['email_body' => 'email', 'personal_note' => 'email', 'cover_hook' => 'email', 'intro' => 'email'] as $k => $ch) {
        if (isset($draft[$k]) && is_string($draft[$k])) {
            $draft[$k] = pm_human_polish($draft[$k], $ch);
        }
    }
    if (!$review) {
        return $draft; // one pass is the default: a second review pass doubles the cost
    }
    $rev = "Review as the sceptical owner of {$p['business']}. Cut anything that could be sent to any other business, anything vague or unsupported by the facts, and padding. Keep placeholders. Return the SAME JSON.\nFacts:\n"
        . json_encode($facts, JSON_UNESCAPED_UNICODE) . "\nDraft:\n" . json_encode($draft, JSON_UNESCAPED_UNICODE);
    $final = pm_agent_json(pm_claude($system, $rev, false, 2200, 'write'));
    if (is_array($final) && !empty($final['pain_points'])) {
        $final['email_subject'] = pm_subject_tidy((string)($final['email_subject'] ?? ''), (array)$lead);
        return $final;
    }
    return $draft;
}

/* ---------------- Reply agent ---------------- */

const PM_REPLY_INTENTS = ['interested', 'question', 'meeting_request', 'not_now', 'not_interested', 'stop', 'out_of_office', 'bounce', 'other'];
/** Intents written by a real person (they set last_reply); bounce, out of office and stop do not. */
const PM_HUMAN_INTENTS = ['interested', 'question', 'meeting_request', 'not_now', 'not_interested'];

if (!function_exists('pm_lost_reasons')) {
    function pm_lost_reasons(): array
    {
        return ['price' => 'Price', 'timing' => 'Timing', 'competitor' => 'Chose a competitor', 'no_need' => 'No need', 'no_trust' => 'Did not trust us yet',
            'not_interested' => 'Not interested', 'no_response' => 'No response', 'other' => 'Other'];
    }
}

/** A YYYY-MM-DD between tomorrow and a year away, else today + $defDays (or '' when $defDays is 0). */
function pm_resume_date(string $d, int $defDays): string
{
    $t = preg_match('/^\d{4}-\d{2}-\d{2}$/', $d) ? strtotime($d) : false;
    if ($t && $t > strtotime('today') && $t <= strtotime('+365 days')) {
        return date('Y-m-d', $t);
    }
    return $defDays > 0 ? date('Y-m-d', strtotime("+$defDays days")) : '';
}

/** WhatsApp reply text: no links, at most $max words (40; more when it is the owner's own interested answer). */
function pm_wa_reply_clean(string $t, int $max = 40): string
{
    $t = trim(preg_replace('#https?://\S+|www\.\S+#i', '', $t));
    $w = preg_split('/\s+/u', $t, -1, PREG_SPLIT_NO_EMPTY) ?: [];
    if (count($w) <= $max) {
        return implode(' ', $w);
    }
    $cut = implode(' ', array_slice($w, 0, $max));
    return preg_match('/^(.{40,}[.!?])(?!.*[.!?])/us', $cut, $m) ? $m[1] : rtrim($cut, ',;: ') . '.';
}

/**
 * Classifies one incoming message and drafts the answer. $ch is 'email' or 'wa' (where they wrote).
 * Returns ['intent','summary','needs_human','reply_subject','reply_body','whatsapp','resume_on','next_step'].
 */
function pm_agent_reply(array $lead, string $incoming, string $ch = 'email'): array
{
    $s = pm_settings();
    $tpl = pm_template();
    $pk = $tpl['packages'][(int)($lead['package'] ?? 0)]['name'] ?? '';
    $thread = array_map(fn($t) => ($t['dir'] === 'in' ? 'THEM' : 'US') . ': ' . $t['text'], array_slice($lead['thread'] ?? [], -6));
    $r = (array)($lead['research'] ?? []);
    $known = array_values(array_filter(array_merge([(string)($r['personal'] ?? '')], array_map(fn($x) => (string)($x['fact'] ?? ''), array_slice((array)($r['discoveries'] ?? []), 0, 5)),
        [(string)($r['website']['verdict'] ?? ''), (string)($lead['reason'] ?? '')])));
    $system = pm_agents_company_brief() . "\n\nA business we contacted has written back to {$s['company_name']}. Before anyone writes, the team sits down and thinks it through, then the answer is written from what they decided.\n"
        . "Intents: interested (wants to know more or talk), question (asks something), meeting_request (proposes or asks for a call, demo or visit), not_now (later), not_interested, "
        . "stop (any request to stop contact, unsubscribe or remove them, in any wording), out_of_office (automatic reply), bounce (delivery failure), other.\n"
        . "The sit-down (sitdown): asked = each thing they asked or want, in plain words; known = what the facts above answer for sure; unknown = what the facts do not settle (a technical detail, a price, an integration, a date): never answer these as if known; "
        . "options = two or three honest ways we could answer or solve it, each with what speaks for it and against it, thought through logically and technically (how it would really work for them day to day, what they would have to do, what could go wrong); "
        . "lines = 4 to 6 short lines of the team talking to each other (never to them), one specific sentence each: research (what we know about them and how they work now), replies (what they really want behind the words), advisor (the technical view: what our product does today, what it does not, what would work), writers (how to say it so it reads like a person), director last (the choice and why); "
        . "decision = the option chosen, in one sentence; to_confirm = what the owner must check or decide before sending (empty when nothing).\n"
        . "The answer (reply_body) follows the decision. Answer every question they asked, directly, in the order they asked it, and say plainly what we can do today. Where something is in unknown, say honestly that you will check it and come back to them, and offer what does work now; never claim an integration, feature, price, date or guarantee that is not in the facts. "
        . "If they ask for a price or a proposal say we will prepare a tailored one and suggest a short call. If they propose a time, do not commit: say we will confirm shortly or ask for two alternatives. "
        . "Write as the person at {$s['company_name']} who signs the email: never name yourself, never mention an agent, an AI, a desk, a sit-down or a colleague by name, and end with your last sentence: no sign-off or name (the app adds the usual signature). "
        . "Length: as long as a complete, useful answer needs. Around 80 to 200 words reads best; go longer when they asked several or technical questions. Plain text, short paragraphs, no links, no bullet symbols (the owner's own answer below, when there is one, keeps its link, its numbered steps and its lines as written). "
        . "Set needs_human true if they are angry, complaining, negotiating price or terms, raise legal or security questions, unknown is not empty, or you are unsure. "
        . "objection: when they hesitate, say not now or say no, the main thing holding them back, one of price, timing, competitor (they already have someone), no_need, no_trust, other; with objection_words, their own words for it (short); both empty otherwise. "
        . "For stop, out_of_office and bounce, reply_body must be empty and sitdown may be empty. "
        . "For not_now and not_interested, write a short, gracious answer (40 to 90 words) that turns a hard no into a soft one: thank them, show you heard their reason in their own words, never argue, push or ask them to reconsider, "
        . "then give one small useful thing or one honest reframe for that reason, from the facts only (price: a smaller first step, never a price; timing: say you will come back when they said; competitor: glad they are looked after, happy to be a second opinion any time; no_need: fair enough, plus one thing worth knowing; no_trust: who we are in plain words and one thing they can check), "
        . "and leave the door open with at most one tiny question, or none. If they plainly want no more messages, two warm sentences and no question. The owner decides whether it goes. "
        . "resume_on: only for not_now, the date (YYYY-MM-DD) they asked to be contacted again, else " . date('Y-m-d', strtotime('+30 days')) . " (today is " . date('Y-m-d') . "). "
        . 'Answer like the best human salesperson would: professional, warm, specific to what they wrote and complete, so it never reads as automated, spam or phishing. ' . (function_exists('pm_trust_flags') ? PM_TRUST_RULES . ' ' : '') . (function_exists('pm_tb_line') ? pm_tb_line((string)($lead['brand'] ?? pm_brand()), 'replies', 3) . ' ' : '')
        . 'tell: a short note to each department that should act on this reply (writers: what it teaches about how we open; director: a hot lead or a lost one and why; followup: stop or change timing; research: a new fact they gave, like a name, a system they use or a number); leave a department empty when there is nothing. '
        . "whatsapp: the same answer as a WhatsApp message, at most 50 words, no subject, no links; empty when reply_body is empty." . (function_exists('pm_share_reply_hint') ? pm_share_reply_hint((string)($lead['brand'] ?? '')) : '') . ' ' . PM_HUMAN_RULES . ' ' . PM_AGENT_RULES;
    $user = "Business: {$lead['name']} ({$lead['city']}), contact: " . ($lead['contact'] ?? '') . ", package we suggested: $pk, their likely need: " . ($lead['pain'] ?? '') . ".\n"
        . ($known ? "What our research found about them:\n- " . implode("\n- ", array_map(fn($k) => mb_substr($k, 0, 240), $known)) . "\n" : '')
        . (($okBrief = function_exists('pm_dm_ok_brief') ? pm_dm_as(pm_brand_norm((string)($lead['brand'] ?? pm_brand())), fn() => pm_dm_ok_brief($lead)) : '') !== ''
            ? $okBrief . "When the intent is interested or they ask how to join or what happens next, reply_body IS that answer, in its words, with its steps, link and notes kept: only add, at the start, one short line answering anything else they asked or said, and leave out a step they have clearly done already. Its WhatsApp version is the base of whatsapp (it may be longer than 50 words).\n" : '') // the owner's own words for a yes (Sales > Targeting and messages)
        . "Conversation so far:\n" . implode("\n", $thread) . "\n\nTheir new message" . ($ch === 'wa' ? ' (on WhatsApp)' : '') . ":\n" . mb_substr($incoming, 0, 4000)
        . "\n\nReturn JSON: {\"intent\",\"summary\":\"one sentence\",\"sitdown\":{\"asked\":[],\"known\":[],\"unknown\":[],\"options\":[{\"option\":\"\",\"for\":\"\",\"against\":\"\"}],\"lines\":[{\"who\":\"research|replies|advisor|writers|director\",\"says\":\"\"}],\"decision\":\"\",\"to_confirm\":\"\"},"
        . "\"needs_human\":bool,\"objection\":\"\",\"objection_words\":\"\",\"reply_subject\",\"reply_body\",\"whatsapp\",\"resume_on\",\"next_step\":\"what the owner should do next\",\"tell\":{\"writers\":\"\",\"director\":\"\",\"followup\":\"\",\"research\":\"\"}}";
    $out = pm_agent_json(pm_claude($system, $user, false, 3000, 'std')); // a real person wrote back: the stronger model thinks it through (only messages from leads get here; STOP, bounces and auto-replies never do)
    if (!is_array($out)) {
        return pm_reply_fallback('Could not be classified.');
    }
    $out['intent'] = in_array($out['intent'] ?? '', PM_REPLY_INTENTS, true) ? $out['intent'] : 'other';
    $out['needs_human'] = !empty($out['needs_human']);
    $out['resume_on'] = $out['intent'] === 'not_now' ? pm_resume_date((string)($out['resume_on'] ?? ''), 30) : '';
    $soft = in_array($out['intent'], ['not_now', 'not_interested'], true);
    $obj = strtolower(trim((string)($out['objection'] ?? '')));
    $out['objection'] = in_array($obj, ['price', 'timing', 'competitor', 'no_need', 'no_trust', 'other'], true) ? $obj : ($soft && function_exists('pm_objection_guess') ? pm_objection_guess($incoming) : '');
    $out['objection_words'] = mb_substr(trim(strip_tags((string)($out['objection_words'] ?? ''))), 0, 160);
    if ($soft) {
        $out['needs_human'] = true; // the gentle answer to a no is the owner's call: never sent on its own
    }
    $out['wa_max'] = $okBrief !== '' && $out['intent'] === 'interested' ? 90 : 40; // the owner's interested answer is longer than a usual WhatsApp reply
    $out['whatsapp'] = pm_wa_reply_clean(pm_human_polish((string)($out['whatsapp'] ?? ''), 'whatsapp'), $out['wa_max']);
    foreach (['reply_body' => 'email', 'reply_subject' => 'subject'] as $k => $chn) {
        if (isset($out[$k]) && is_string($out[$k])) {
            $out[$k] = pm_human_polish($out[$k], $chn);
        }
    }
    $out['reply_body'] = pm_reply_strip_signoff((string)($out['reply_body'] ?? '')); // the app adds the real signature
    $out['whatsapp'] = pm_reply_strip_signoff($out['whatsapp']);
    $out['sitdown'] = pm_reply_sitdown_clean($out['sitdown'] ?? null);
    if ($out['sitdown'] && $out['sitdown']['unknown']) {
        $out['needs_human'] = true; // something they asked is not in our facts: the owner settles it before it goes
    }
    return $out;
}

/**
 * The team's sit-down about a reply, tidied: ['asked','known','unknown' => [text], 'options' => [['option','for','against']], 'lines' => [[who, says]], 'decision', 'to_confirm'],
 * or [] when the model gave none (STOP, a bounce, an automatic reply).
 */
function pm_reply_sitdown_clean($sd): array
{
    if (!is_array($sd)) {
        return [];
    }
    $txt = fn($v, int $n = 300) => mb_substr(trim(strip_tags(is_scalar($v) ? (string)$v : '')), 0, $n);
    $list = fn($v) => array_values(array_filter(array_map(fn($x) => $txt($x, 240), array_slice(is_array($v) ? $v : [$v], 0, 6)), fn($x) => $x !== ''));
    $options = [];
    foreach (array_slice((array)($sd['options'] ?? []), 0, 3) as $o) {
        $o = is_array($o) ? $o : ['option' => $o];
        if ($txt($o['option'] ?? '') !== '') {
            $options[] = ['option' => $txt($o['option']), 'for' => $txt($o['for'] ?? ''), 'against' => $txt($o['against'] ?? '')];
        }
    }
    $lines = [];
    foreach (array_slice((array)($sd['lines'] ?? []), 0, 6) as $ln) {
        $who = strtolower($txt(is_array($ln) ? ($ln['who'] ?? '') : 'replies', 40));
        $who = ['researcher' => 'research', 'writer' => 'writers', 'reply' => 'replies', 'technical' => 'advisor', 'product' => 'advisor'][$who] ?? $who;
        $says = $txt(is_array($ln) ? ($ln['says'] ?? '') : $ln, 260);
        if ($says !== '' && in_array($who, ['research', 'replies', 'advisor', 'writers', 'director', 'followup', 'sender'], true)) {
            $lines[] = [$who, $says];
        }
    }
    $out = ['asked' => $list($sd['asked'] ?? []), 'known' => $list($sd['known'] ?? []), 'unknown' => $list($sd['unknown'] ?? []), 'options' => $options, 'lines' => $lines,
        'decision' => $txt($sd['decision'] ?? ''), 'to_confirm' => $txt($sd['to_confirm'] ?? '')];
    return $out['lines'] || $out['options'] || $out['decision'] !== '' ? $out : [];
}

/** The sit-down about their reply, kept on the lead like the morning sit-down (so the morning run does not talk it over again) and in the agents' conversation. */
function pm_reply_sitdown_keep(array &$lead, array $sd, array $r): void
{
    if (!$sd) {
        return;
    }
    $lead['sitdown'] = ['at' => date('Y-m-d H:i'), 'kind' => 'reply', 'lines' => $sd['lines'], 'action' => 'reply', 'angle' => $sd['decision'], 'why' => (string)($r['summary'] ?? ''),
        'asked' => $sd['asked'], 'known' => $sd['known'], 'unknown' => $sd['unknown'], 'options' => $sd['options'], 'to_confirm' => $sd['to_confirm']];
    if (function_exists('pm_talk')) {
        $brand = (string)($lead['brand'] ?? pm_brand());
        foreach ($sd['lines'] as $i => [$who, $says]) {
            pm_talk($brand, $who, ($i === 0 ? 'About the reply from ' . ($lead['name'] ?? 'a lead') . ': ' : '') . $says);
        }
    }
}

/**
 * The team sits down again about the last message they sent and writes the answer afresh (the "Team sit-down" button on a lead that wrote back).
 * The message is not added to the conversation again; the answer that was there can be brought back with Undo. Returns what happened.
 */
function pm_reply_rethink(array &$lead): string
{
    $thread = (array)($lead['thread'] ?? []);
    $lastIn = null;
    foreach (array_reverse($thread, true) as $i => $t) {
        if (($t['dir'] ?? '') === 'in' && trim((string)($t['text'] ?? '')) !== '') {
            $lastIn = $i;
            break;
        }
    }
    if ($lastIn === null) {
        throw new RuntimeException('There is no message from them to talk over.');
    }
    foreach (array_slice($thread, $lastIn + 1) as $t) {
        if (($t['dir'] ?? '') === 'out') { // answered already (here or found in the Sent folder): nothing waits, and no new draft reopens it
            throw new RuntimeException('Their last message was already answered on ' . substr((string)($t['at'] ?? ''), 0, 16) . '.');
        }
    }
    $ch = ($thread[$lastIn]['ch'] ?? '') === 'wa' ? 'wa' : 'email';
    $before = $lead;
    $before['thread'] = array_slice($thread, 0, $lastIn); // what had been said when they wrote it
    $r = pm_agent_reply($before, (string)$thread[$lastIn]['text'], $ch);
    if (trim((string)($r['reply_body'] ?? '')) === '' && trim((string)($r['whatsapp'] ?? '')) === '') {
        throw new RuntimeException('The team could not write an answer this time. Try again, or write it yourself.');
    }
    $old = (array)($lead['reply_draft'] ?? []);
    if ($old) {
        $lead['reword_prev'] = ['slot' => 'reply_draft', 'data' => array_intersect_key($old, ['subject' => 1, 'body' => 1, 'whatsapp' => 1])];
    }
    $subject = $ch === 'email' && trim((string)($lead['last_in_subject'] ?? '')) !== '' ? 'Re: ' . $lead['last_in_subject'] : (trim((string)($old['subject'] ?? '')) ?: trim((string)($r['reply_subject'] ?? ''))); // in their thread
    $lead['reply_draft'] = ['subject' => $subject, 'body' => trim((string)$r['reply_body']), 'whatsapp' => pm_wa_reply_clean((string)($r['whatsapp'] ?? ''), (int)($r['wa_max'] ?? 40)),
        'needs_human' => !empty($r['needs_human']), 'next_step' => (string)($r['next_step'] ?? ''), 'ch' => $ch] + array_intersect_key($old, ['attach' => 1]);
    if (empty($lead['awaiting_reply_since'])) {
        $lead['awaiting_reply_since'] = date('Y-m-d H:i');
    }
    pm_reply_sitdown_keep($lead, (array)($r['sitdown'] ?? []), $r);
    pm_lead_note($lead, 'Team sit-down on their message: ' . ((string)($r['sitdown']['decision'] ?? '') ?: 'answer written again'));
    return (string)($r['sitdown']['decision'] ?? '') ?: 'The team talked their message over and wrote the answer again.';
}

/** What to record when nothing could classify the message: it goes to the owner. */
function pm_reply_fallback(string $why): array
{
    return ['intent' => 'other', 'summary' => $why, 'needs_human' => true, 'reply_subject' => '', 'reply_body' => '', 'whatsapp' => '', 'resume_on' => '', 'next_step' => 'Read it and reply yourself.'];
}

/** A cheap local check that catches STOP requests even if the model were to miss one. */
function pm_looks_like_stop(string $text): bool
{
    return (bool)preg_match('/^\s*(stop|unsubscribe|remove me|opt[- ]?out)\b|\b(do not|don\'t|dont|please do not|stop)\s+(contact(ing)?|email(ing)?|message|messaging|write to|writing to|send(ing)?)\b|\bremove (me|us) from\b|\bunsubscribe\b/i', mb_substr($text, 0, 600));
}

/** Someone on the do-not-contact list explicitly asking to hear from us again. */
function pm_wants_resume(string $text): bool
{
    return (bool)preg_match('/\b(re-?subscribe|resume (contact|emails?|messages?)|(you (may|can)|please|feel free to) (contact|email|message|write to) me again|start (contacting|emailing|messaging) me again)\b/i', mb_substr($text, 0, 600));
}

/** A result that needs no model: STOP, a bounce notice, an automatic out-of-office, a do-not-contact lead writing again. Null = ask the model. */
function pm_reply_precheck(array $lead, string $text, array $m = []): ?array
{
    $mk = fn(string $intent, string $why, array $x = []) => $x + ['intent' => $intent, 'summary' => $why, 'needs_human' => false, 'reply_subject' => '', 'reply_body' => '', 'whatsapp' => '', 'resume_on' => '', 'next_step' => ''];
    if (pm_looks_like_stop($text)) {
        return $mk('stop', 'STOP request');
    }
    if (!empty($m['dsn'])) {
        return $mk('bounce', 'Delivery failure notice' . (!empty($m['dsn_why']) ? ': ' . $m['dsn_why'] : ''), ['failed' => (string)($m['failed'] ?? ''), 'hard' => ($m['dsn_kind'] ?? 'hard') !== 'soft', 'auth' => ($m['dsn_kind'] ?? '') === 'auth',
            'kind' => (string)($m['dsn_kind'] ?? 'hard'), 'why' => (string)($m['dsn_why'] ?? '')]);
    }
    if (!empty($m['auto']) && preg_match('/out of office|auto.?reply|automatic reply|vacation|away from (the )?office/i', ($m['subject'] ?? '') . ' ' . $text)) {
        return $mk('out_of_office', 'Automatic out-of-office reply');
    }
    if (($lead['status'] ?? '') === 'optout' && !pm_wants_resume($text)) {
        return $mk('other', 'Message from a do-not-contact lead (logged only)');
    }
    return null;
}

/** Record a hard bounce: remember the bad address, clear it so nothing is sent to it, and let the plan ask for another contact. */
function pm_mark_bounced(array &$lead, string $addr, bool $hard = true): void
{
    $addr = strtolower(trim($addr)) ?: strtolower((string)($lead['email'] ?? ''));
    if (!$hard) {
        pm_lead_note($lead, "Temporary delivery problem for $addr (address kept)");
        return;
    }
    $lead['email_bad'] = $addr;
    $lead['bounced_at'] = date('Y-m-d H:i');
    $lead['email'] = '';
    unset($lead['followup_draft']);
    pm_lead_note($lead, "Email to $addr bounced; address cleared. Find another contact.");
}

/** Keep the last 20 Message-IDs we sent to a lead, so replies and bounces can be matched to it. */
function pm_lead_add_msgid(array &$lead, string $mid): void
{
    if ($mid !== '') {
        $lead['msg_ids'] = array_slice(array_values(array_unique(array_merge((array)($lead['msg_ids'] ?? []), [$mid]))), -20);
    }
}

/** A lead's stored Message-IDs plus one more (the lead found by id, else by email), for passing to pm_lead_mark which overwrites fields. */
function pm_lead_msgids_merged(string $leadId, string $email, string $mid): array
{
    $snap = $GLOBALS['PM_LEADS_SNAP'] ?? null; // reading must not disturb a caller's own load/save cycle
    $leads = pm_leads();
    if ($snap === null) {
        unset($GLOBALS['PM_LEADS_SNAP']);
    } else {
        $GLOBALS['PM_LEADS_SNAP'] = $snap;
    }
    $l = $leads[$leadId] ?? null;
    if ($l === null && $email !== '') {
        foreach ($leads as $x) {
            if (strcasecmp((string)($x['email'] ?? ''), $email) === 0) {
                $l = $x;
                break;
            }
        }
    }
    $tmp = ['msg_ids' => (array)($l['msg_ids'] ?? [])];
    pm_lead_add_msgid($tmp, $mid);
    return $tmp['msg_ids'];
}

/** We have just answered them (email, WhatsApp or auto): the ball is in their court again. */
function pm_reply_sent(array &$lead, string $text, string $ch = 'email', string $msgid = ''): void
{
    $now = date('Y-m-d H:i');
    $lead['thread'][] = ['dir' => 'out', 'at' => $now, 'text' => mb_substr($text, 0, 3000), 'ch' => $ch === 'wa' ? 'wa' : 'email'];
    $lead['last_out'] = $now;
    if (function_exists('pm_lead_mark_by')) {
        pm_lead_mark_by($lead);
    }
    unset($lead['awaiting_reply_since']);
    $lead['reply_draft'] = null;
    if (($lead['status'] ?? '') === 'replied') {
        $lead['status'] = 'contacted';
        $lead['followups'] = 0;
        $lead['last_contacted'] = $now;
    }
    pm_lead_add_msgid($lead, $msgid);
}

/* ---------------- Funnel marks (proposal sent / opened / signed) ---------------- */

/** The lead a funnel event belongs to: by id, else email (or an attached address), else exact business name. Null if none. */
function pm_funnel_find(array $leads, string $leadId, string $email, string $business): ?string
{
    if (isset($leads[$leadId])) {
        return $leadId;
    }
    $email = strtolower(trim($email));
    if ($email !== '') {
        foreach ($leads as $k => $l) {
            if (strtolower((string)($l['email'] ?? '')) === $email || in_array($email, array_map('strtolower', (array)($l['alt_emails'] ?? [])), true)) {
                return (string)$k;
            }
        }
    }
    if (trim($business) !== '') {
        foreach ($leads as $k => $l) {
            if (strcasecmp(trim((string)$l['name']), trim($business)) === 0) {
                return (string)$k;
            }
        }
    }
    return null;
}

/**
 * Advance a lead through the funnel without ever moving it backwards. Uses P3's pm_lead_mark when it exists, else a local version.
 * $status '' = only merge $extra. A signature ('won') also reopens a lead that had been marked lost. Never throws. Returns whether a lead was found.
 */
function pm_funnel_mark(string $leadId, string $email, string $business, string $status, array $extra = []): bool
{
    $snap = $GLOBALS['PM_LEADS_SNAP'] ?? null; // so the caller's own load/save cycle is not disturbed
    $restore = function () use ($snap) {
        if ($snap === null) {
            unset($GLOBALS['PM_LEADS_SNAP']);
        } else {
            $GLOBALS['PM_LEADS_SNAP'] = $snap;
        }
    };
    try {
        $leads = pm_leads();
        $id = pm_funnel_find($leads, $leadId, $email, $business);
        if ($id !== null && $status === 'won' && ($leads[$id]['status'] ?? '') === 'lost') {
            $leads[$id]['status'] = 'proposal'; // they signed: a lost lead is live again
            unset($leads[$id]['lost_reason']);
            pm_lead_note($leads[$id], 'Reopened: they signed');
            pm_leads_save($leads);
        }
        if (function_exists('pm_lead_mark')) {
            $ok = (bool)pm_lead_mark($leadId, $email, $business, $status, $extra);
            $restore();
            return $ok;
        }
        if ($id === null) {
            $restore();
            return false;
        }
        $rank = ['new' => 0, 'qualified' => 0, 'drafted' => 0, 'contacted' => 1, 'replied' => 2, 'proposal' => 3, 'won' => 4];
        $cur = (string)($leads[$id]['status'] ?? 'new');
        if ($cur === 'optout') {
            $restore();
            return false; // never touched
        }
        if ($status !== '' && isset($rank[$status]) && $cur !== 'lost' && ($rank[$status] > ($rank[$cur] ?? 0))) {
            $leads[$id]['status'] = $status;
            pm_lead_note($leads[$id], 'Marked ' . strtolower(PM_LEAD_STATUSES[$status] ?? $status));
            if ($status === 'won' && empty($leads[$id]['won_at'])) {
                $leads[$id]['won_at'] = date('Y-m-d H:i');
            }
        }
        foreach ($extra as $k => $v) {
            if (!in_array($k, ['id', 'brand', 'status'], true)) {
                $leads[$id][$k] = $v;
            }
        }
        $leads[$id]['updated'] = date('Y-m-d H:i');
        pm_leads_save($leads);
        $restore();
        return true;
    } catch (Throwable $e) {
        $restore();
        return false;
    }
}

/* ---------------- Mail reading (IMAP) ---------------- */

/** Where to read replies for a brand: IMAP_* (or its SMTP login) for ProManaged IT, TM_IMAP_* (or TM_SMTP_*) for Travel Malawi. */
/**
 * The inbox server when only the sending server is known. Many hosts use one name for both (mail.example.com), but the big providers do not: their SMTP name does
 * not answer on the IMAP port, so replies were never read. Known providers are mapped; any other "smtp." name is tried as it is, then as "imap." and "mail.".
 * Returns the hosts to try, best first.
 */
function pm_imap_hosts_for(string $smtpHost): array
{
    $h = strtolower(trim($smtpHost));
    $known = ['smtp.privateemail.com' => 'mail.privateemail.com', 'smtp.gmail.com' => 'imap.gmail.com', 'smtp.googlemail.com' => 'imap.gmail.com', 'smtp.office365.com' => 'outlook.office365.com',
        'smtp-mail.outlook.com' => 'outlook.office365.com', 'smtp.zoho.com' => 'imap.zoho.com', 'smtppro.zoho.com' => 'imappro.zoho.com', 'smtp.mail.yahoo.com' => 'imap.mail.yahoo.com',
        'smtp.titan.email' => 'imap.titan.email', 'smtp.hostinger.com' => 'imap.hostinger.com', 'smtpout.secureserver.net' => 'imap.secureserver.net', 'smtp.ionos.com' => 'imap.ionos.com'];
    if ($h === '') {
        return [];
    }
    if (isset($known[$h])) {
        return [$known[$h]];
    }
    return str_starts_with($h, 'smtp.') ? array_values(array_unique([$h, 'imap.' . substr($h, 5), 'mail.' . substr($h, 5)])) : [$h];
}

/** Opens the inbox connection, trying each candidate host: [stream|null, host used, error]. */
function pm_imap_open(array $c, int $timeout)
{
    if (!pm_live()) { // dormant switch (SALES_MERGE_PLAN.md S3b)
        pm_dormant_note('pm_imap_open');
        return [null, (string)($c['host'] ?? ''), 'sales is dormant: the inbox is not read'];
    }
    $scheme = $c['secure'] === 'none' ? 'tcp' : 'ssl';
    $verify = strtolower(pm_env()['IMAP_VERIFY'] ?? 'on') !== 'off'; // only turn off if PHP has no CA bundle and you accept the risk
    $err = '';
    foreach ((array)($c['hosts'] ?? [$c['host']]) as $host) {
        $ctx = stream_context_create(['ssl' => ['verify_peer' => $verify, 'verify_peer_name' => $verify]]);
        $fp = @stream_socket_client("$scheme://$host:{$c['port']}", $en, $es, $timeout, STREAM_CLIENT_CONNECT, $ctx);
        if ($fp) {
            return [$fp, $host, ''];
        }
        $err = $err === '' ? (string)$es : $err;
    }
    return [null, (string)$c['host'], $err];
}

function pm_imap_settings(string $brand = 'promanaged'): array
{
    $c = pm_imap_settings_raw($brand);
    $c['hosts'] = $c['explicit'] ? [$c['host']] : pm_imap_hosts_for($c['host']);
    $c['host'] = $c['hosts'][0] ?? '';
    unset($c['explicit']);
    return $c;
}

/** The inbox login as configured: an IMAP host of its own, else the sending server's ('explicit' says which). */
function pm_imap_settings_raw(string $brand = 'promanaged'): array
{
    $e = pm_env();
    if (pm_brand_is_custom($brand)) { // an added business: its own .env keys, else the mailbox typed in its settings
        $p = pm_brand_env_prefix($brand);
        $sm = (array)pm_brand_setting($brand, 'smtp', []);
        $im = (array)pm_brand_setting($brand, 'imap', []);
        return [
            'explicit' => isset($e[$p . 'IMAP_HOST']) || (!isset($e[$p . 'SMTP_HOST']) && trim((string)($im['host'] ?? '')) !== ''),
            'host' => $e[$p . 'IMAP_HOST'] ?? $e[$p . 'SMTP_HOST'] ?? (trim((string)($im['host'] ?? '')) ?: (string)($sm['host'] ?? '')),
            'port' => (int)($e[$p . 'IMAP_PORT'] ?? ($im['port'] ?? 993)), 'secure' => strtolower($e[$p . 'IMAP_SECURE'] ?? ($im['secure'] ?? 'ssl')),
            'user' => $e[$p . 'IMAP_USER'] ?? $e[$p . 'SMTP_USER'] ?? (string)($sm['username'] ?? ''), 'pass' => $e[$p . 'IMAP_PASS'] ?? $e[$p . 'SMTP_PASS'] ?? (string)($sm['password'] ?? ''),
        ];
    }
    $p = $brand === 'travel' && pm_tm_smtp_from_env() ? 'TM_' : '';
    return [
        'explicit' => isset($e[$p . 'IMAP_HOST']),
        'host' => $e[$p . 'IMAP_HOST'] ?? $e[$p . 'SMTP_HOST'] ?? '', 'port' => (int)($e[$p . 'IMAP_PORT'] ?? 993), 'secure' => strtolower($e[$p . 'IMAP_SECURE'] ?? 'ssl'),
        'user' => $e[$p . 'IMAP_USER'] ?? $e[$p . 'SMTP_USER'] ?? '', 'pass' => $e[$p . 'IMAP_PASS'] ?? $e[$p . 'SMTP_PASS'] ?? '',
    ];
}

/** The distinct mailboxes to read: one per brand, and only once if both brands share the same account. */
function pm_imap_boxes(): array
{
    $boxes = [];
    foreach (pm_brand_ids() as $b) {
        $c = pm_imap_settings($b);
        if ($c['host'] !== '' && $c['user'] !== '' && $c['pass'] !== '') {
            $k = strtolower($c['host'] . '|' . $c['user']);
            $brands = (array)($boxes[$k]['brands'] ?? []);
            $boxes[$k] = $c + ['key' => $k];
            $boxes[$k]['brands'] = array_merge($brands, [$b]); // the businesses this mailbox answers for: replies are matched to their leads first
        }
    }
    return array_values($boxes);
}

function pm_imap_ready(): bool
{
    return (bool)pm_imap_boxes();
}

/** Send one IMAP command and return its full response (handles {n} literals). */
function pm_imap_cmd($fp, string $tag, string $cmd): string
{
    fwrite($fp, "$tag $cmd\r\n");
    $resp = '';
    while (($line = fgets($fp, 65536)) !== false) {
        $resp .= $line;
        if (preg_match('/\{(\d+)\}\r?\n$/', $line, $m)) {
            $need = (int)$m[1];
            while ($need > 0 && ($chunk = fread($fp, min(65536, $need))) !== false && $chunk !== '') {
                $resp .= $chunk;
                $need -= strlen($chunk);
            }
            continue;
        }
        if (str_starts_with($line, "$tag ")) {
            break;
        }
    }
    return $resp;
}

/** Logs in to a mailbox and out again without reading anything: [ok, message]. $GLOBALS['PM_IMAP_CHECK_STUB'] (tests) replaces the network. */
function pm_imap_login_check(array $c): array
{
    if ($c['host'] === '' || $c['user'] === '' || $c['pass'] === '') {
        return [false, 'no inbox login is set up yet'];
    }
    if (isset($GLOBALS['PM_IMAP_CHECK_STUB']) && is_callable($GLOBALS['PM_IMAP_CHECK_STUB'])) {
        return $GLOBALS['PM_IMAP_CHECK_STUB']($c);
    }
    [$fp, $host, $es] = pm_imap_open($c, 15);
    if (!$fp) {
        return [false, 'could not reach ' . implode(' or ', (array)($c['hosts'] ?? [$c['host']])) . ": $es (set IMAP_HOST in .env to the inbox server your mail host gives you)"];
    }
    $c['host'] = $host;
    stream_set_timeout($fp, 15);
    fgets($fp, 4096);
    $q = fn($v) => '"' . addcslashes($v, '"\\') . '"';
    $ok = str_contains(pm_imap_cmd($fp, 'a1', 'LOGIN ' . $q($c['user']) . ' ' . $q($c['pass'])), 'a1 OK');
    pm_imap_cmd($fp, 'z', 'LOGOUT');
    fclose($fp);
    return $ok ? [true, 'logged in to ' . $c['host'] . ' as ' . $c['user'] . '; nothing was read'] : [false, 'the mail server refused the login'];
}

/**
 * Recent messages from the inbox: [{uid, message_id, from_email, from_name, subject, text, auto}].
 * Messages are only peeked, never marked read or deleted.
 */
function pm_imap_recent(array $c, int $days = 14, int $max = 80, array $done = []): array
{
    [$fp, $host, $es] = pm_imap_open($c, 20);
    if (!$fp) {
        throw new RuntimeException("Could not reach the mail server {$c['host']}: $es" . (str_contains((string)$es, 'certificate') || str_contains((string)$es, 'SSL') ? ' (If PHP has no certificate bundle, set openssl.cafile in php.ini, or IMAP_VERIFY=off in .env to accept the risk.)' : ''));
    }
    stream_set_timeout($fp, 30);
    fgets($fp, 4096); // greeting
    $q = fn($v) => '"' . addcslashes($v, '"\\') . '"';
    if (!str_contains(pm_imap_cmd($fp, 'a1', 'LOGIN ' . $q($c['user']) . ' ' . $q($c['pass'])), 'a1 OK')) {
        fclose($fp);
        throw new RuntimeException('The mail server refused the login. Check IMAP_USER and IMAP_PASS (or SMTP_USER and SMTP_PASS) in .env.');
    }
    $sel = pm_imap_cmd($fp, 'a2', 'SELECT INBOX');
    $validity = preg_match('/UIDVALIDITY (\d+)/i', $sel, $vm) ? $vm[1] : '0';
    $search = pm_imap_cmd($fp, 'a3', 'UID SEARCH SINCE ' . date('d-M-Y', strtotime("-$days days")));
    preg_match('/\* SEARCH([\d ]*)/', $search, $m);
    // only messages not handled yet, oldest first: a long weekend away drains over a few checks instead of the oldest ones being skipped for ever
    $uids = array_slice(array_values(array_diff(array_filter(explode(' ', trim($m[1] ?? ''))), array_map('strval', (array)($done[$validity] ?? [])))), 0, $max);
    $out = [];
    foreach ($uids as $n => $uid) {
        $raw = pm_imap_cmd($fp, 'f' . $n, "UID FETCH $uid (BODY.PEEK[]<0.80000>)");
        $a = strpos($raw, "\n");
        $msg = substr($raw, $a === false ? 0 : $a + 1);
        $msg = preg_replace('/\r?\n\)\r?\nf' . $n . ' OK.*$/s', '', $msg);
        $out[] = ['uid' => (int)$uid, 'uidv' => $validity] + pm_parse_mail($msg);
    }
    pm_imap_cmd($fp, 'z', 'LOGOUT');
    fclose($fp);
    return $out;
}

/** Parse a raw email into sender, subject, plain text (quoted history removed), threading ids, an automatic-reply flag and bounce (DSN) details. */
function pm_parse_mail(string $raw): array
{
    [$head, $body] = array_pad(preg_split('/\r?\n\r?\n/', $raw, 2), 2, '');
    $h = fn(string $k) => preg_match('/^' . preg_quote($k, '/') . ':\s*(.*(?:\r?\n[ \t].*)*)/mi', $head, $m) ? trim(preg_replace('/\r?\n[ \t]+/', ' ', $m[1])) : '';
    $from = mb_decode_mimeheader($h('From'));
    preg_match('/<([^>]+)>/', $from, $fm);
    $email = strtolower(trim($fm[1] ?? preg_replace('/[^\w.@+-]/', '', $from)));
    $text = pm_mime_text($head, $body);
    $text = preg_split('/\r?\n(?:On .{5,120} wrote:|-{2,}\s*Original Message|From:\s.+\r?\nSent:|_{5,})/is', $text)[0];
    $text = trim(implode("\n", array_filter(explode("\n", $text), fn($l) => !str_starts_with(ltrim($l), '>'))));
    $auto = preg_match('/^(auto-submitted:\s*(?!no)|x-autoreply|x-autorespond|precedence:\s*(bulk|auto_reply|junk))/mi', $head)
        || preg_match('/mailer-daemon|postmaster|no-?reply/i', $email);
    $subject = mb_decode_mimeheader($h('Subject'));
    preg_match_all('/<[^>\s]+>/', $h('In-Reply-To') . ' ' . $h('References'), $ids);
    return ['message_id' => $h('Message-ID') ?: md5($raw), 'from_email' => $email, 'from_name' => trim(preg_replace('/<.*>/', '', $from), " \"'"),
        'subject' => $subject, 'text' => $text, 'auto' => (bool)$auto,
        'bulk' => (bool)preg_match('/^(list-unsubscribe|list-id):/mi', $head), 'in_reply_to' => array_values(array_unique($ids[0]))]
        + pm_dsn_info($raw, $head, $from . ' ' . $email, $subject, $text);
}


/**
 * Is this a delivery-status (bounce) notice? Returns [] or ['dsn'=>true,'dsn_kind'=>'hard'|'blocked'|'soft'|'auth'|'ok','dsn_why','failed','failed_all','orig_ids'].
 * Reads every common form: a standard report (multipart/report), the mail system writing as mailer-daemon, postmaster or Microsoft Exchange, and plain notices
 * whose subject and words say it ("Delivery to the following recipient failed permanently", "Your message couldn't be delivered", "Address not found",
 * "Undelivered Mail Returned to Sender", "Mail delivery failed", "Recipient address rejected", "User unknown"...).
 */
function pm_dsn_info(string $raw, string $head, string $from, string $subject, string $text): array
{
    $report = (bool)preg_match('/^Content-Type:\s*multipart\/report/mi', $head);
    $daemon = (bool)preg_match('/mailer-daemon|postmaster|microsoftexchange|mail delivery (sub)?system|mail delivery service/i', $from);
    $subj = (bool)preg_match('/undeliver|delivery status|delivery (has )?failed|delivery failure|failure notice|returned mail|could not be delivered|couldn.?t be delivered|mail delivery|not delivered|address not found|message blocked|delivery incomplete|returned to sender/i', $subject);
    $evidence = (bool)preg_match('/^(Final-Recipient|X-Failed-Recipients|Diagnostic-Code):|^Status:\s*[245]\.\d/mi', $raw);
    $says = (bool)preg_match('/failed permanently|could not be delivered|couldn.?t be delivered|wasn.?t delivered|address not found|recipient address rejected|user unknown|unknown user|no such (user|recipient|mailbox)|mailbox (unavailable|not found|does not exist|is disabled)|does not exist|account (is )?(disabled|inactive|suspended)|domain (name )?not found|host (or domain name )?not found|\b5[0-9]{2}[ -]5\.\d+\.\d+|permanent (error|failure)|delivery has failed|returned to sender/i', mb_substr($text, 0, 6000));
    if (!($report || $daemon || ($subj && ($evidence || $says)))) {
        return [];
    }
    $rx = '/[A-Za-z0-9._%+\-]+@[A-Za-z0-9.\-]+\.[A-Za-z]{2,}/';
    $c = [];
    if (preg_match_all('/^X-Failed-Recipients:\s*(.+)$/mi', $raw, $m)) {
        preg_match_all($rx, implode(' ', $m[1]), $mm);
        $c = array_merge($c, $mm[0]);
    }
    if (preg_match_all('/^(?:Final|Original)-Recipient:\s*(?:rfc822;)?\s*<?([^\s<>;]+@[^\s<>;]+)/mi', $raw, $m)) {
        $c = array_merge($c, $m[1]);
    }
    preg_match_all($rx, $text, $mm);
    $c = array_merge($c, $mm[0]);
    $own = function_exists('pm_own_addresses') ? pm_own_addresses() : [];
    $c = array_values(array_unique(array_filter(array_map(fn($a) => strtolower(rtrim(trim($a), '.>')), $c), fn($a) => $a !== '' && !preg_match('/^(mailer-daemon|postmaster|no-?reply)@/', $a)
        && !str_contains(strtolower($from), $a) && !in_array($a, $own, true))));
    $all = mb_substr($raw, 0, 30000);
    // the server's own words: "550 No such recipient here", "Diagnostic-Code: smtp; 550 5.1.1 ...", Gmail's "Technical details of permanent failure: ..."
    $why = '';
    if (preg_match('/^Diagnostic-Code:\s*(?:smtp;\s*)?(.+)$/mi', $all, $dm)) {
        $why = $dm[1];
    } elseif (preg_match('/Technical details of (?:permanent|temporary) failure:\s*(?:\R\s*)*(.+)/i', $text, $dm)) {
        $why = $dm[1];
    } elseif (preg_match('/\b([45][0-9]{2}[ :-]+(?:[45]\.\d+\.\d+ )?[^\r\n]{4,140})/', $text, $dm)) {
        $why = $dm[1];
    } elseif (preg_match('/(address not found|user unknown|no such user|mailbox (?:full|unavailable|not found)|does not exist|domain not found)[^\r\n]{0,100}/i', $text, $dm)) {
        $why = $dm[0];
    }
    $why = mb_substr(trim((string)preg_replace('/\s+/', ' ', strip_tags($why))), 0, 200);
    $kind = 'hard';
    if (preg_match('/^Status:\s*([245])\.(\d+)\.(\d+)/mi', $raw, $sm)) {
        $kind = ['2' => 'ok', '4' => 'soft', '5' => 'hard'][$sm[1]];
    } elseif (preg_match('/\b4[0-9]{2}[ -]4\.\d+\.\d+|mailbox (is )?full|over quota|quota exceeded|temporar|try again later|deferred|greylist|will (retry|keep trying)|delivery (is )?delayed/i', $all)) {
        $kind = 'soft';
    }
    if ($kind === 'hard' && preg_match('/5\.7\.2[3-7]\b|sender is unauthenticated|requires all senders to authenticate|(SPF|DKIM|DMARC)\b[^\n]{0,80}\b(fail|did not pass|not pass)/i', $all)) {
        $kind = 'auth'; // refused because OUR domain is not authenticated: the address is not to blame
    } elseif ($kind === 'hard' && preg_match('/5\.7\.1\b|blocked|blacklist|block ?list|spam|rejected (for|due to|by) (policy|content)|policy reasons|not (allowed|authori[sz]ed) to send|access denied|message rejected/i', $why . ' ' . mb_substr($text, 0, 3000))
        && !preg_match('/user unknown|no such|does not exist|address not found|5\.1\.[0-9]/i', $why . ' ' . mb_substr($text, 0, 3000))) {
        $kind = 'blocked'; // their server refuses our mail: the address may be fine, but we cannot reach them there
    }
    preg_match_all('/^Message-ID:\s*(<[^>\s]+>)/mi', $raw, $oi);
    return ['dsn' => true, 'dsn_kind' => $kind, 'dsn_why' => $why, 'failed' => $c[0] ?? '', 'failed_all' => array_slice($c, 0, 8), 'orig_ids' => array_values(array_unique($oi[1]))];
}

function pm_mime_text(string $head, string $body): string
{
    $ct = preg_match('/^Content-Type:\s*([^;\r\n]+)(.*(?:\r?\n[ \t].*)*)/mi', $head, $m) ? strtolower(trim($m[1])) : 'text/plain';
    $params = $m[2] ?? '';
    if (str_starts_with($ct, 'multipart/') && preg_match('/boundary="?([^";\r\n]+)"?/i', $params, $b)) {
        $plain = $html = '';
        foreach (preg_split('/\r?\n--' . preg_quote($b[1], '/') . '(?:--)?/', $body) as $part) {
            [$ph, $pb] = array_pad(preg_split('/\r?\n\r?\n/', ltrim($part, "\r\n"), 2), 2, '');
            $t = pm_mime_text($ph, $pb);
            if (preg_match('/^Content-Type:\s*text\/html/mi', $ph)) {
                $html = $html ?: $t;
            } elseif (!preg_match('/^Content-Disposition:\s*attachment/mi', $ph) && $t !== '') {
                $plain = $plain ?: $t;
            }
        }
        return $plain !== '' ? $plain : $html;
    }
    if (!str_starts_with($ct, 'text/')) {
        return '';
    }
    $enc = preg_match('/^Content-Transfer-Encoding:\s*(\S+)/mi', $head, $e) ? strtolower($e[1]) : '7bit';
    $body = match ($enc) { 'base64' => (string)base64_decode($body), 'quoted-printable' => quoted_printable_decode($body), default => $body };
    $cs = preg_match('/charset="?([\w-]+)"?/i', $params, $c) ? $c[1] : 'UTF-8';
    if (strcasecmp($cs, 'utf-8') !== 0) {
        $body = @mb_convert_encoding($body, 'UTF-8', $cs) ?: $body;
    }
    if ($ct === 'text/html') {
        $body = html_entity_decode(strip_tags(preg_replace('#<(br|/p|/div|/tr)\b[^>]*>#i', "\n", preg_replace('#<(style|script).*?</\1>#is', '', $body))), ENT_QUOTES, 'UTF-8');
    }
    return trim($body);
}

/* ---------------- Processing replies ---------------- */

function pm_msgid_norm(string $s): string
{
    return strtolower(trim($s, " \t<>"));
}

/** A subject without Re:/Fwd: prefixes, lower case, for comparing with the subjects we wrote. */
function pm_subject_key(string $s): string
{
    return strtolower(trim(preg_replace('/\s+/', ' ', preg_replace('/^(\s*(re|fwd?|aw|sv)\s*:\s*)+/i', '', $s))));
}

/**
 * The lead a message belongs to. Order: our Message-IDs in In-Reply-To/References, exact email (also addresses attached by hand),
 * the failed recipient of a bounce notice, the same company domain (not free mail), then "Re:" plus a subject we drafted (only if unique).
 * $m is the parsed message (see pm_parse_mail); without it only the sender address is used.
 */
function pm_match_lead(array $leads, string $email, array $m = []): ?string
{
    $email = strtolower($email);
    $dsn = !empty($m['dsn']);
    $ids = array_filter(array_unique(array_map('pm_msgid_norm', array_merge((array)($m['in_reply_to'] ?? []), (array)($m['orig_ids'] ?? [])))));
    if ($ids) {
        foreach ($leads as $id => $l) {
            foreach ((array)($l['msg_ids'] ?? []) as $mid) {
                if (in_array(pm_msgid_norm((string)$mid), $ids, true)) {
                    return $id;
                }
            }
        }
    }
    $contacted = fn($l) => !empty($l['sent']) || !empty($l['last_contacted']) || !empty($l['wa_sent']);
    if ($dsn) { // the sender is the mail system: look at who it could not reach (its address, an earlier or a colleague's address, or the send log)
        return pm_bounce_find_lead($leads, (array)($m['failed_all'] ?? []));
    }
    $d = pm_email_domain($email);
    $domainHit = null;
    $best = '';
    foreach ($leads as $id => $l) {
        if (!$contacted($l)) {
            continue; // only people we have written to
        }
        $le = strtolower((string)($l['email'] ?? ''));
        if ($email !== '' && ($le === $email || in_array($email, array_map('strtolower', (array)($l['alt_emails'] ?? [])), true))) {
            return $id;
        }
        if ($d !== '' && !in_array($d, PM_FREE_MAIL, true) && pm_email_domain($le) === $d && (string)($l['last_contacted'] ?? '') >= $best) {
            $domainHit = $id; // several people at one company: the one we wrote to most recently
            $best = (string)($l['last_contacted'] ?? '');
        }
    }
    if ($domainHit !== null) {
        return $domainHit;
    }
    $subj = (string)($m['subject'] ?? '');
    if (preg_match('/^\s*re\s*:/i', $subj)) {
        $key = pm_subject_key($subj);
        $hits = [];
        foreach ($leads as $id => $l) {
            if (!$contacted($l)) {
                continue;
            }
            foreach ([$l['drafts']['email_subject'] ?? '', $l['followup_draft']['email_subject'] ?? '', $l['reply_draft']['subject'] ?? ''] as $ds) {
                if ($key !== '' && pm_subject_key((string)$ds) === $key) {
                    $hits[$id] = 1;
                }
            }
        }
        if (count($hits) === 1) {
            return (string)array_key_first($hits);
        }
    }
    return null;
}

/**
 * Apply the Reply agent's decision to a lead. $send is a callback(array $lead, string $subject, string $body, array $attachments): array [ok, error, msgid?]
 * used only in auto mode. $ch is where they wrote ('email'|'wa'). Returns a one-line description of what happened.
 * States: STOP always wins (optout). An optout lead stays optout and gets no draft unless it explicitly asks to resume. won/proposal/lost keep
 * their status (a decline after a proposal moves it to lost) and are marked awaiting a reply. not_now/out-of-office only snooze.
 */
function pm_apply_reply(array &$lead, string $text, array $r, string $mode, ?callable $send, string $ch = 'email'): string
{
    $now = date('Y-m-d H:i');
    $ch = $ch === 'wa' ? 'wa' : 'email';
    $status = (string)($lead['status'] ?? '');
    $intent = pm_looks_like_stop($text) ? 'stop' : (string)($r['intent'] ?? 'other');
    if (!in_array($intent, PM_REPLY_INTENTS, true)) {
        $intent = 'other';
    }
    if ($intent !== 'bounce') {
        $lead['thread'][] = ['dir' => 'in', 'at' => $now, 'text' => mb_substr($text, 0, 3000), 'ch' => $ch];
        pm_lead_note($lead, 'Reply (' . str_replace('_', ' ', $intent) . '): ' . ($r['summary'] ?? ''));
    }
    $lead['reply_intent'] = $intent;
    if (in_array($intent, PM_HUMAN_INTENTS, true)) {
        $lead['last_reply'] = $now; // bounce, out of office and stop are not replies
        unset($lead['approved_at'], $lead['send_after'], $lead['followup_approved']); // they wrote back: no queued cold email or follow-up goes out on its own
    }
    unset($lead['followup_draft']);

    if ($intent === 'stop') {
        if ($status !== 'optout') {
            $lead['prev_status'] = $status;
        }
        $lead['status'] = 'optout';
        $lead['optout_at'] = $lead['optout_at'] ?? $now;
        $lead['reply_draft'] = null;
        unset($lead['awaiting_reply_since'], $lead['snooze_until'], $lead['want_proposal']);
        return 'asked us to stop; marked do not contact';
    }
    if ($status === 'optout') {
        if ($intent === 'bounce' || !pm_wants_resume($text)) {
            $lead['reply_draft'] = null;
            return 'do-not-contact lead wrote again; logged only';
        }
        $lead['status'] = $status = 'replied'; // they explicitly asked to hear from us again
        unset($lead['optout_at']);
        pm_lead_note($lead, 'Asked to be contacted again');
    }
    switch ($intent) {
        case 'bounce':
            function_exists('pm_ml_mark_bounce') && pm_ml_mark_bounce((string)($r['failed'] ?? '') ?: (string)($lead['email'] ?? ''), !empty($r['auth']) ? 'auth' : (($r['hard'] ?? true) ? 'hard' : 'soft'));
            if (!empty($r['auth']) && function_exists('pm_auth_failed')) {
                return pm_auth_failed($lead);
            }
            $bt = pm_bounce_triage($lead, (string)($r['failed'] ?? ''), (string)($r['kind'] ?? (($r['hard'] ?? true) ? 'hard' : 'soft')), (string)($r['why'] ?? '')); // the Contact Finder's triage (lib/bounces.php)
            return $bt !== '' ? $bt : 'bounce already known';
        case 'out_of_office':
            $lead['snooze_until'] = date('Y-m-d', strtotime('+7 days'));
            return 'automatic reply; paused 7 days';
        case 'not_now':
        case 'not_interested':
            $obj = (string)($r['objection'] ?? '');
            if ($obj !== '' && $obj !== 'other') { // what holds them back: the next move (lib/soften.php) and the win-back are built on it
                $lead['objection'] = ['kind' => $obj, 'words' => (string)($r['objection_words'] ?? ''), 'at' => $now];
            }
            $soft = trim((string)($r['reply_body'] ?? '')) !== '' || trim((string)($r['whatsapp'] ?? '')) !== ''; // the gentle answer that keeps the door open, for the owner to send or skip
            $theirs = trim((string)($lead['last_in_subject'] ?? ''));
            $lead['reply_draft'] = $soft ? ['subject' => $ch === 'email' && $theirs !== '' ? 'Re: ' . $theirs : (trim((string)($r['reply_subject'] ?? '')) ?: 'Re: ' . ($lead['drafts']['email_subject'] ?? 'your reply')),
                'body' => trim((string)($r['reply_body'] ?? '')), 'whatsapp' => pm_wa_reply_clean((string)($r['whatsapp'] ?? ''), 40), 'needs_human' => true, 'next_step' => (string)($r['next_step'] ?? ''), 'ch' => $ch, 'soft' => $intent] : null;
            unset($lead['awaiting_reply_since']);
            if ($soft) {
                $lead['awaiting_reply_since'] = $now; // shown under Needs reply until the owner sends it or presses No answer needed
                pm_reply_sitdown_keep($lead, (array)($r['sitdown'] ?? []), $r);
            }
            if ($intent === 'not_now') {
                $lead['snooze_until'] = pm_resume_date((string)($r['resume_on'] ?? ''), 30); // cadence is not bumped: no followups / last_contacted change
                return 'not now; will be picked up again on ' . $lead['snooze_until'] . ($soft ? '; a gentle answer is drafted for you' : '');
            }
            unset($lead['want_proposal'], $lead['snooze_until']);
            if ($status === 'won') {
                $lead['awaiting_reply_since'] = $now; // a customer: the owner should read it
                return 'not interested (customer; status kept, please read it)';
            }
            $lead['status'] = 'lost';
            $lead['lost_at'] = $now;
            $lead['lost_reason'] = $status === 'lost' && !empty($lead['lost_reason']) ? $lead['lost_reason'] : (in_array($obj, ['price', 'timing', 'competitor', 'no_need', 'no_trust'], true) ? $obj : 'not_interested');
            if (function_exists('pm_soften_winback_days')) {
                $lead['winback_after'] = date('Y-m-d', strtotime('+' . pm_soften_winback_days($obj) . ' days'));
            }
            return 'not interested' . ($obj !== '' && $obj !== 'other' ? ' (' . str_replace('_', ' ', $obj) . ')' : '') . ($soft ? '; a gentle answer is drafted for you' : '');
    }
    if (in_array($intent, ['interested', 'question', 'meeting_request'], true)) {
        unset($lead['objection']); // they came round: the move is to book the next step
    }
    $keep = in_array($status, ['won', 'proposal', 'lost'], true);
    if (!$keep) {
        $lead['status'] = 'replied';
    }
    if (empty($lead['awaiting_reply_since'])) {
        $lead['awaiting_reply_since'] = $now;
    }
    unset($lead['snooze_until']); // they wrote: any pause is over
    if (in_array($intent, ['interested', 'question', 'meeting_request'], true)) {
        $lead['want_proposal'] = true;
    }
    $theirs = trim((string)($lead['last_in_subject'] ?? ''));
    $subject = $ch === 'email' && $theirs !== '' ? 'Re: ' . $theirs : (trim((string)($r['reply_subject'] ?? '')) ?: 'Re: ' . ($lead['drafts']['email_subject'] ?? 'your reply')); // in their thread, under their own subject
    $lead['reply_draft'] = ['subject' => $subject, 'body' => trim((string)($r['reply_body'] ?? '')), 'whatsapp' => pm_wa_reply_clean((string)($r['whatsapp'] ?? ''), (int)($r['wa_max'] ?? 40)),
        'needs_human' => !empty($r['needs_human']), 'next_step' => (string)($r['next_step'] ?? ''), 'ch' => $ch];
    pm_reply_sitdown_keep($lead, (array)($r['sitdown'] ?? []), $r);
    $kitBrand = (string)($lead['brand'] ?? pm_brand());
    $want = function_exists('pm_share_wanted_docs') ? pm_share_wanted_docs($kitBrand, $text) : [];
    if (!$want && function_exists('pm_share_wanted_docs') && preg_match('/\battach/i', (string)$lead['reply_draft']['body'])) {
        $want = pm_share_wanted_docs($kitBrand, 'please send the pack'); // the answer says the pack is attached: then it is
    }
    if ($want && ($lead['reply_draft']['body'] !== '' || $lead['reply_draft']['whatsapp'] !== '')) { // they asked for the pack: it is attached, and its link goes in the WhatsApp answer
        [$lead['reply_draft']['body'], $lead['reply_draft']['whatsapp']] = pm_share_reply_text($kitBrand, $want, (string)$lead['reply_draft']['body'], (string)$lead['reply_draft']['whatsapp']);
        $lead['reply_draft']['attach'] = $want;
    }
    // Auto mode answers only plain questions and interest by email. A call or meeting time is never committed without the owner.
    if ($mode === 'auto' && $send && $ch === 'email' && !$keep && empty($r['needs_human']) && in_array($intent, ['interested', 'question'], true) && $lead['reply_draft']['body'] !== ''
        && !pm_outreach_lint($subject, $lead['reply_draft']['body'], false, true) && filter_var($lead['email'] ?? '', FILTER_VALIDATE_EMAIL)) {
        $res = $send($lead, $subject, $lead['reply_draft']['body'], function_exists('pm_share_attachments') ? pm_share_attachments($kitBrand, (array)($lead['reply_draft']['attach'] ?? [])) : []);
        if (!empty($res[0])) {
            $body = $lead['reply_draft']['body'];
            pm_reply_sent($lead, $body, 'email', (string)($res[2] ?? ''));
            pm_lead_note($lead, 'Auto-replied');
            return "$intent; replied automatically";
        }
    }
    return "$intent; reply drafted for you";
}

/**
 * Classify (no model for STOP, bounces, automatic out-of-office or a do-not-contact lead) and apply one incoming message.
 * Returns [what happened, result array]. A reached daily AI budget never loses the message: it is logged for the owner.
 */
function pm_handle_incoming(array &$lead, string $text, string $ch = 'email', array $m = [], string $mode = 'draft', ?callable $send = null, ?callable $classify = null): array
{
    $r = pm_reply_precheck($lead, $text, $m);
    if ($ch === 'email' && empty($m['dsn']) && ($subj = trim((string)preg_replace('/^\s*((re|fwd?|aw|sv)\s*:\s*)+/i', '', (string)($m['subject'] ?? '')))) !== '') {
        $lead['last_in_subject'] = mb_substr($subj, 0, 150); // the answer goes back under their subject
    }
    if ($r === null) {
        try {
            $r = ($classify ?? 'pm_agent_reply')($lead, $text, $ch);
        } catch (Throwable $e) {
            if (stripos($e->getMessage(), 'budget') === false) {
                throw $e;
            }
            $r = pm_reply_fallback('Daily AI budget reached: read it and reply yourself.');
        }
    }
    if (function_exists('pm_tb_post') && is_array($r['tell'] ?? null)) { // Mphatso, head of Replies, tells each department what this reply means for it
        foreach (['writers', 'director', 'followup', 'research'] as $dept) {
            $note = trim((string)($r['tell'][$dept] ?? ''));
            if ($note !== '' && mb_strlen($note) > 8) {
                pm_tb_post((string)($lead['brand'] ?? pm_brand()), 'replies', $dept, ($lead['name'] ?? 'A lead') . ': ' . $note, 'tell:' . $dept . ':' . ($lead['id'] ?? ''));
            }
        }
    }
    return [pm_apply_reply($lead, $text, $r, $mode, $send, $ch), $r];
}

/** Every address that is ours (messages from these are our own copies, not replies). */
function pm_own_addresses(): array
{
    $own = [];
    $was = pm_brand();
    foreach (pm_brand_ids() as $b) {
        pm_brand_set($b);
        $s = pm_settings();
        foreach ([$s['smtp']['from_email'] ?? '', $s['smtp']['username'] ?? '', $s['email'] ?? ''] as $a) {
            $own[] = strtolower(trim((string)$a));
        }
    }
    pm_brand_set($was);
    $e = pm_env();
    $ownKeys = [];
    foreach (pm_brand_ids() as $ob) {
        foreach (['SMTP_USER', 'SMTP_FROM', 'IMAP_USER'] as $ok) {
            $ownKeys[] = pm_brand_env_prefix($ob) . $ok;
        }
    }
    foreach ($ownKeys as $k) {
        $own[] = strtolower(trim((string)($e[$k] ?? '')));
    }
    return array_values(array_filter(array_unique($own)));
}

/* ---- Replies we could not match to a lead: kept for the owner, never dropped ---- */

function pm_inbox_unmatched_update(callable $fn): mixed
{
    $lock = @fopen(PM_DATA . '/inbox_unmatched.lock', 'c');
    if ($lock) {
        flock($lock, LOCK_EX);
    }
    try {
        $list = pm_load('inbox_unmatched', fn() => []);
        $res = $fn($list);
        pm_save('inbox_unmatched', array_slice(array_values($list), 0, 50));
        return $res;
    } finally {
        if ($lock) {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }
}

/** A machine's report, not a person writing (DMARC and TLS reports, delivery and system notices): never an unmatched reply. */
function pm_inbox_is_report(string $from, string $subject): bool
{
    return (bool)preg_match('/dmarc|tls-?rpt|noreply|no-reply|do-not-reply|donotreply|mailer-daemon|postmaster|notifications?@|bounce/i', $from)
        || (bool)preg_match('/^\s*(report domain:|dmarc aggregate report|aggregate report|report-id|tls report)/i', $subject);
}

/** The saved unmatched messages, newest first (reads only; creates nothing). */
function pm_inbox_unmatched_list(): array
{
    $f = PM_DATA . '/inbox_unmatched.json';
    $l = is_file($f) ? json_decode((string)file_get_contents($f), true) : [];
    return is_array($l) ? array_values(array_filter($l, fn($u) => is_array($u) && !pm_inbox_is_report((string)($u['from'] ?? ''), (string)($u['subject'] ?? '')))) : [];
}

function pm_inbox_unmatched_add(array $m): void
{
    $uid = md5((string)$m['message_id']);
    pm_inbox_unmatched_update(function (array &$list) use ($m, $uid) {
        foreach ($list as $it) {
            if (($it['uid'] ?? '') === $uid) {
                return;
            }
        }
        array_unshift($list, ['uid' => $uid, 'from' => (string)$m['from_email'], 'name' => (string)($m['from_name'] ?? ''), 'subject' => mb_substr((string)$m['subject'], 0, 200),
            'snippet' => mb_substr(preg_replace('/\s+/', ' ', (string)$m['text']), 0, 300), 'text' => mb_substr((string)$m['text'], 0, 3000), 'at' => date('Y-m-d H:i'), 'msgid' => (string)$m['message_id']]);
    });
}

/**
 * Makes a lead of an email from someone who is not one (Leads > Unmatched replies, Sales > Mailbox): a lead of $brand that waits for our answer, with their email as
 * the first message of the thread, so the Replies head and Talk it over can answer it like any reply. No AI. A lead of that business with the same address is used
 * instead of a second one. The email leaves the unmatched list, and the mailbox shows it linked. $m: addr, name, business, subject, text, snippet, at, msgid, summary.
 * Returns the lead's id.
 */
function pm_lead_from_email(string $brand, array $m, string $from = 'mailbox'): string
{
    $addr = strtolower(trim((string)($m['addr'] ?? '')));
    $addr = filter_var($addr, FILTER_VALIDATE_EMAIL) ? $addr : '';
    $person = trim((string)($m['name'] ?? ''));
    $dom = $addr !== '' && function_exists('pm_mb_domain') ? pm_mb_domain($addr) : '';
    $name = trim((string)($m['business'] ?? '')) ?: ($person !== '' ? $person : ($dom !== '' ? $dom : ($addr !== '' ? $addr : 'Email enquiry')));
    $at = trim((string)($m['at'] ?? '')) ?: date('Y-m-d H:i');
    $subject = trim((string)($m['subject'] ?? ''));
    $msgid = (string)($m['msgid'] ?? '');
    $id = '';
    pm_update('leads', function (array $leads) use ($brand, $addr, $person, $dom, $name, $at, $subject, $msgid, $m, $from, &$id) {
        foreach ($leads as $lid => $l) {
            if ($addr !== '' && pm_brand_norm((string)($l['brand'] ?? 'promanaged')) === $brand && in_array($addr, array_map('strtolower', array_merge([(string)($l['email'] ?? '')], (array)($l['alt_emails'] ?? []))), true)) {
                $id = (string)$lid; // already a lead: nothing new to make
                return $leads;
            }
        }
        $id = pm_lead_id($name, '', $brand);
        if (isset($leads[$id])) {
            return $leads;
        }
        $now = date('Y-m-d H:i');
        $leads[$id] = ['id' => $id, 'brand' => $brand, 'name' => mb_substr($name, 0, 120), 'type' => 'Enquiry', 'city' => '', 'address' => '', 'website' => $dom, 'phone' => '',
            'email' => $addr, 'whatsapp' => '', 'contact' => $person !== '' && !str_contains($person, '@') ? $person : '', 'contact_title' => '', 'evidence' => [],
            'need_signals' => [mb_substr(trim((string)($m['summary'] ?? '')) ?: $subject, 0, 240)], 'score' => 70, 'status' => 'replied', 'notes' => [], 'drafts' => [], 'sent' => [], 'followups' => 0,
            'created' => $now, 'updated' => $now, 'source' => 'email', 'src' => ['kind' => $from], 'awaiting_reply_since' => $at, 'last_reply' => $at,
            'thread' => [['dir' => 'in', 'at' => $at, 'text' => trim($subject . "\n\n" . (string)(($m['text'] ?? '') ?: ($m['snippet'] ?? ''))), 'ch' => 'email']]]
            + ($msgid !== '' ? ['last_in_id' => $msgid] : []);
        pm_lead_note($leads[$id], 'Made from an email ' . ($from === 'inbox' ? 'we could not match to a lead' : 'in the mailbox') . ' (' . ($subject !== '' ? $subject : 'no subject') . ')');
        return $leads;
    }, fn() => []);
    if ($msgid !== '') {
        pm_inbox_unmatched_take(md5($msgid));
        if (function_exists('pm_mb_update')) { // the same email in the mailbox list shows the lead
            pm_mb_update($brand, function ($s) use ($msgid, $id) {
                foreach ((array)$s['items'] as $k => $it) {
                    if (($it['msgid'] ?? '') === $msgid && empty($it['lead'])) {
                        $s['items'][$k]['lead'] = $id;
                        $s['items'][$k]['how'] = 'made a lead by you';
                        $s['items'][$k]['kind'] = 'lead';
                    }
                }
                return $s;
            });
        }
    }
    return $id;
}

/** Remove one unmatched message (by its uid) and return it, or null. */
function pm_inbox_unmatched_take(string $uid): ?array
{
    return pm_inbox_unmatched_update(function (array &$list) use ($uid) {
        foreach ($list as $i => $it) {
            if (($it['uid'] ?? '') === $uid) {
                unset($list[$i]);
                return $it;
            }
        }
        return null;
    });
}

/**
 * Handle already-fetched messages against $leads. $report collects what the owner may need to hear about.
 * Returns the number of replies applied.
 */
function pm_inbox_process(array $messages, array &$leads, array &$seen, string $mode, ?callable $send, array &$report, ?callable $classify = null): int
{
    $own = pm_own_addresses();
    $handled = 0;
    foreach ($messages as $m) {
        $mid = (string)$m['message_id'];
        if (in_array($mid, $seen, true)) {
            continue;
        }
        $seen[] = $mid;
        if (in_array($m['from_email'], $own, true)) {
            continue; // our own copy of something we sent
        }
        $dsn = !empty($m['dsn']);
        $boxBrands = (array)($m['brands'] ?? []);
        $id = ($boxBrands ? pm_match_lead(array_filter($leads, fn($l) => in_array((string)($l['brand'] ?? 'promanaged'), $boxBrands, true)), $m['from_email'], $m) : null)
            ?? pm_match_lead($leads, $m['from_email'], $m); // the business whose mailbox it reached first, then any
        $stopSubj = !$dsn && pm_looks_like_stop((string)($m['subject'] ?? '')); // our List-Unsubscribe header sends "STOP" in the subject, often with no text
        if ($id === null) {
            if (!$dsn && empty($m['auto']) && empty($m['bulk']) && trim((string)$m['text']) !== '' && !pm_inbox_is_report((string)$m['from_email'], (string)($m['subject'] ?? ''))) {
                pm_inbox_unmatched_add($m);
                $report['unmatched'][] = ['from' => $m['from_email'], 'subject' => (string)$m['subject']];
                pm_agent_log('Reply', 'Unmatched reply from ' . $m['from_email'] . ' kept for you to attach to a lead');
            }
            continue;
        }
        if ($dsn && ($m['dsn_kind'] ?? '') === 'ok') {
            continue; // a delivery receipt, nothing to do
        }
        if ($stopSubj) {
            $m['text'] = 'STOP (subject: ' . mb_substr((string)$m['subject'], 0, 80) . ')' . (trim((string)$m['text']) !== '' ? "\n\n" . $m['text'] : '');
        }
        if (!$dsn && trim((string)$m['text']) === '') {
            continue;
        }
        if (!$dsn && !$stopSubj && !empty($m['auto']) && !preg_match('/out of office|auto.?reply|automatic reply|vacation|away from (the )?office/i', $m['subject'] . ' ' . $m['text'])) {
            pm_lead_note($leads[$id], 'Automatic message received (ignored)');
            continue;
        }
        pm_brand_set((string)($leads[$id]['brand'] ?? 'promanaged')); // answer as the brand the lead was approached by
        $prevIn = $leads[$id]['last_in_id'] ?? null;
        if (!$dsn && strlen($mid) < 200) {
            $leads[$id]['last_in_id'] = $mid; // an automatic answer threads under this message
        }
        $leads[$id]['_reply_to'] = $m['from_email']; // an automatic answer goes to the person who wrote, not only the main address (never saved)
        try {
            [$what, $r] = pm_handle_incoming($leads[$id], $dsn ? 'Delivery failure notice' : (string)$m['text'], 'email', $m, $mode, $send, $classify);
            unset($leads[$id]['_reply_to']);
        } catch (Throwable $e) {
            unset($leads[$id]['_reply_to']);
            pm_agent_log('Reply', $leads[$id]['name'] . ': ' . $e->getMessage());
            array_pop($seen); // try again next time
            if ($prevIn === null) {
                unset($leads[$id]['last_in_id']);
            } else {
                $leads[$id]['last_in_id'] = $prevIn;
            }
            continue;
        }
        if (!$dsn && empty($m['auto']) && strtolower((string)($leads[$id]['email'] ?? '')) !== $m['from_email'] && $m['from_email'] !== '' && !pm_looks_like_stop((string)$m['text'])
            && !in_array($m['from_email'], array_map('strtolower', (array)($leads[$id]['alt_emails'] ?? [])), true)) {
            $leads[$id]['alt_emails'] = array_slice(array_merge((array)($leads[$id]['alt_emails'] ?? []), [$m['from_email']]), -5); // same company, another person: later mail matches
        }
        pm_agent_log('Reply', $leads[$id]['name'] . ': ' . $what);
        $handled++;
        if (function_exists('pm_tb_post') && in_array((string)$r['intent'], ['interested', 'question', 'meeting_request', 'not_now', 'not_interested'], true) && trim((string)($r['summary'] ?? '')) !== '') {
            $tbB = (string)($leads[$id]['brand'] ?? 'promanaged');
            pm_tb_post($tbB, 'replies', 'writers', $leads[$id]['name'] . ' replied (' . str_replace('_', ' ', (string)$r['intent']) . '): ' . $r['summary'], 'reply:' . $id);
            in_array((string)$r['intent'], ['not_interested', 'not_now'], true) && pm_tb_post($tbB, 'replies', 'director', $leads[$id]['name'] . ' said no for now: ' . $r['summary'], 'no:' . $id);
        }
        $item = ['id' => $id, 'name' => (string)$leads[$id]['name'], 'brand' => (string)($leads[$id]['brand'] ?? 'promanaged'), 'intent' => (string)$r['intent'], 'summary' => (string)($r['summary'] ?? ''),
            'needs_human' => !empty($r['needs_human']), 'what' => $what, 'status' => (string)($leads[$id]['status'] ?? '')];
        $report[$r['intent'] === 'bounce' ? 'bounces' : 'replies'][] = $item;
    }
    return $handled;
}

/** Checks the inbox, classifies replies from known leads and updates them. Returns [count handled, message]. $report gets the details. */
function pm_inbox_poll(?callable $send = null, ?array &$report = null): array
{
    $report = ['replies' => [], 'bounces' => [], 'unmatched' => []];
    if (!pm_imap_ready()) {
        return [0, 'Mail reading is not set up (IMAP_HOST, IMAP_USER, IMAP_PASS in .env).'];
    }
    $seen = pm_load('inbox_seen', fn() => []);
    $uidState = pm_load('inbox_uids', fn() => []); // per mailbox: the UIDs already handled, so they are not downloaded again
    $leads = pm_leads();
    $mode = pm_agents_config('promanaged')['reply_mode'] ?? 'draft';
    $was = pm_brand();
    $messages = [];
    $read = array_intersect_key(pm_load('inbox_read', fn() => []), array_flip(array_column(pm_imap_boxes(), 'key'))); // per mailbox: when it was last read, and the last error (the overview warns when it goes stale)
    try {
        foreach (pm_imap_boxes() as $box) { // each brand's own inbox (read once when they share an account)
            try {
                foreach (pm_imap_recent($box, 14, 80, (array)($uidState[$box['key']] ?? [])) as $m) {
                    $messages[] = $m + ['brands' => $box['brands'], 'box' => $box['key']];
                }
                $read[$box['key']] = ['ok' => time(), 'err' => '', 'brands' => $box['brands']];
            } catch (Throwable $e) {
                pm_agent_log('Reply', 'Inbox check failed for ' . $box['user'] . ': ' . $e->getMessage());
                $read[$box['key']] = ['ok' => (int)($read[$box['key']]['ok'] ?? 0), 'err' => mb_substr($e->getMessage(), 0, 300), 'err_at' => time(), 'brands' => $box['brands']];
            }
        }
        pm_save('inbox_read', $read);
        $handled = pm_inbox_process($messages, $leads, $seen, $mode, $send, $report);
        if (function_exists('pm_ml_sync_sent') && ($synced = pm_ml_sync_sent($leads))) {
            $report['synced'] = $synced;
        }
    } finally {
        pm_brand_set($was); // the inbox answers each lead as its own business: never leave the caller as another one
    }
    foreach ($messages as $m) { // handled (or deliberately skipped) messages are not fetched again; a failed one stays for the next check
        if (in_array((string)$m['message_id'], $seen, true) && !empty($m['uid'])) {
            $uidState[$m['box']][$m['uidv']][] = (int)$m['uid'];
        }
    }
    foreach ($uidState as $bk => $byV) {
        foreach ((array)$byV as $v => $list) {
            $uidState[$bk][$v] = array_slice(array_values(array_unique(array_map('intval', (array)$list))), -3000);
        }
    }
    // what was handled is recorded first: if saving the leads then fails, the same message is not answered twice on the next check
    pm_save('inbox_seen', array_slice($seen, -2000));
    pm_save('inbox_uids', $uidState);
    pm_leads_save($leads);
    $extra = count($report['unmatched']) ? ' ' . count($report['unmatched']) . ' could not be matched to a lead: see "Unmatched replies".' : '';
    return [$handled, ($handled ? "$handled repl" . ($handled === 1 ? 'y' : 'ies') . ' handled.' : 'No new replies.') . $extra];
}

/**
 * How fresh the inbox of a business is: ['age' => seconds since it was last read (null = never), 'err' => the last error, ''].
 * Reads data/inbox_read.json only (written by pm_inbox_poll); no network.
 */
function pm_inbox_read_status(string $brand): array
{
    $read = pm_load('inbox_read', fn() => []);
    $ok = null;
    $err = '';
    foreach (pm_imap_boxes() as $box) {
        if (!in_array($brand, (array)$box['brands'], true)) {
            continue;
        }
        $r = (array)($read[$box['key']] ?? []);
        $ok = (int)($r['ok'] ?? 0) ?: null;
        $err = (int)($r['err_at'] ?? 0) > (int)($r['ok'] ?? 0) ? (string)($r['err'] ?? '') : '';
    }
    return ['age' => $ok === null ? null : max(0, time() - $ok), 'err' => $err];
}

/** "12 minutes", "3 hours", "2 days": how long ago, in words. */
function pm_inbox_ago(int $s): string
{
    return $s < 5400 ? max(1, intdiv($s, 60)) . ' minutes' : ($s < 172800 ? intdiv($s, 3600) . ' hours' : intdiv($s, 86400) . ' days');
}

/**
 * The open app keeps the inbox read when the scheduler does not: when any mailbox was last read over 20 minutes ago, lib/poll_run.php is started in the
 * background (it has its own lock and 10-minute throttle, so many open pages start at most one). Nothing waits for it and no AI runs in the page itself.
 */
function pm_inbox_kick(): bool
{
    if (!pm_live()) { // dormant switch (SALES_MERGE_PLAN.md S3b)
        pm_dormant_note('pm_inbox_kick');
        return false;
    }
    if (PHP_SAPI === 'cli' || !pm_imap_ready() || !pm_can_spawn() || !function_exists('pm_php_binary')) {
        return false;
    }
    $read = pm_load('inbox_read', fn() => []);
    $stale = false;
    foreach (pm_imap_boxes() as $box) {
        $stale = $stale || time() - (int)($read[$box['key']]['ok'] ?? 0) > 1200;
    }
    $f = PM_DATA . '/poll_state.json';
    $polled = is_file($f) ? (int)(json_decode((string)file_get_contents($f), true)['at'] ?? 0) : 0;
    if (!$stale || time() - $polled < 600) {
        return false;
    }
    $script = __DIR__ . '/poll_run.php';
    $php = pm_php_binary();
    if (PHP_OS_FAMILY === 'Windows') {
        pclose(popen('start /B "" "' . $php . '" "' . $script . '" > NUL 2>&1', 'r'));
    } else {
        exec(escapeshellarg($php) . ' ' . escapeshellarg($script) . ' > /dev/null 2>&1 &');
    }
    return true;
}

/**
 * A reply ends where its words end: a sign-off the AI added ("Warm regards, Mphatso") is cut, since the app adds the real signature when it sends.
 * Only a closing line on its own (with up to three short name or title lines after it), or a last line that is only an agent's first name, is cut.
 */
function pm_reply_strip_signoff(string $body): string
{
    $t = rtrim(str_replace("\r\n", "\n", $body));
    $t = (string)preg_replace('/\n[ \t]*(?:(?:warm(?:est)?|kind|best|many|with)\s+)?(?:regards|wishes|thanks|thank you|cheers|sincerely|best|yours(?: sincerely| faithfully| truly)?)[ \t]*[,.!]?[ \t]*(?:\n[^\n]{0,60}){0,4}$/iu', '', $t);
    $names = defined('PM_AGENT_FIRST') ? array_values((array)PM_AGENT_FIRST) : ['Mphatso'];
    if (function_exists('pm_agent_first')) {
        $names[] = pm_agent_first('replies');
    }
    $lines = explode("\n", $t);
    if (count($lines) > 1 && in_array(trim(trim((string)end($lines)), '-,. '), $names, true)) {
        array_pop($lines);
        $t = implode("\n", $lines);
    }
    return rtrim($t);
}

/** What goes under every answer we send, exactly as sent: the business's default signature (written under Targeting and messages, else the usual one) and the STOP line. */
function pm_reply_signature(): string
{
    $s = pm_settings();
    $mine = function_exists('pm_dm_signature') ? pm_dm_signature() : null;
    $sig = array_filter([$s['signatory_name'] ?? '', ($s['signatory_name'] ?? '') !== '' ? ($s['signatory_title'] ?? '') : '', $s['company_name'], $s['phone'] ?? '', $s['website'] ?? '']);
    return ($mine ?? "Kind regards,\n" . implode("\n", $sig)) . "\n\n(Reply STOP at any time and we will stop contacting you.)";
}

/** Send an answer to a lead. Returns [ok, error, msgid]. Replies are not first contact, so they do not use the first-email limits. */
function pm_send_reply(array $lead, string $subject, string $body, array $attachments = []): array
{
    $s = pm_settings();
    if (($lead['status'] ?? '') === 'optout' || pm_suppressed(pm_leads_read(), (string)($lead['email'] ?? ''), (string)($lead['id'] ?? ''))) {
        return [false, 'That address asked not to be contacted.', ''];
    }
    $from = $s['smtp']['from_email'] ?: ($s['email'] ?? '');
    $hdr = ['List-Unsubscribe' => '<mailto:' . $from . '?subject=STOP>'];
    if (!empty($lead['last_in_id'])) { // threads under their message
        $hdr['In-Reply-To'] = $hdr['References'] = (string)$lead['last_in_id'];
    }
    $to = (string)($lead['email'] ?? '');
    $rt = strtolower(trim((string)($lead['_reply_to'] ?? '')));
    if ($rt !== '' && filter_var($rt, FILTER_VALIDATE_EMAIL) && !pm_suppressed(pm_leads_read(), $rt, (string)($lead['id'] ?? ''))) {
        $to = $rt; // the colleague who wrote gets the answer
    }
    return pm_mail($s, ['to' => $to, 'subject' => $subject, 'body' => pm_reply_strip_signoff($body) . "\n\n" . pm_reply_signature(),
        'headers' => $hdr, 'attachments' => $attachments, 'kind' => 'reply', 'lead' => (string)($lead['id'] ?? '')]);
}
