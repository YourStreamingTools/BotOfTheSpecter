import { useEffect, useState } from 'react'
import type { Me } from '../auth'
import { dismissGuideForever, dismissGuideNow, fetchBotMod, fetchOnboarding, guideDismissedNow, makeBotMod } from '../onboarding'

function goTo(e: React.MouseEvent, path: string) {
  if (e.metaKey || e.ctrlKey || e.shiftKey || e.button !== 0) return
  e.preventDefault(); window.history.pushState({}, '', path); window.dispatchEvent(new PopStateEvent('popstate')); window.scrollTo(0, 0)
}

function L({ to, children }: { to: string; children: React.ReactNode }) {
  return <a className="welcome-link" href={to} onClick={(e) => goTo(e, to)}>{children}</a>
}

type Step = { title: string; icon: string; intro: string; how: React.ReactNode[]; action?: 'mod' }

const STEPS: Step[] = [
  {
    title: 'Make the bot a moderator', icon: 'fa-user-shield',
    intro: 'The bot needs moderator status to work properly in your chat.',
    how: [<>Press the button below and the dashboard adds the bot for you.</>, <>Or type <code>/mod BotOfTheSpecter</code> in your Twitch chat and press Enter.</>],
    action: 'mod',
  },
  {
    title: 'Join the bot to your channel', icon: 'fa-right-to-bracket',
    intro: 'Nothing works until the bot has joined your channel.',
    how: [<>Open <L to="/bot">Bot Control</L>.</>, <>Press <b>Join my channel</b> on the bot card.</>, <>Watch your chat for <b>SpecterSystems joined your channel, connected and ready!</b> Once you see it, you are set.</>],
  },
  {
    title: 'Make a command', icon: 'fa-terminal',
    intro: 'Commands let viewers type something like !socials and get an instant reply.',
    how: [<>Open <L to="/custom-commands">Custom Commands</L> and find <b>Add a custom command</b>.</>, <>Type the command name, for example <code>socials</code>.</>, <>Type the reply the bot should send, then press <b>Add command</b>.</>, <>Prefer chat? <code>!addcommand socials Follow me on X!</code> does the same.</>],
  },
  {
    title: 'Upload your media', icon: 'fa-photo-film',
    intro: 'Sounds, videos and images live in one library you can reuse everywhere.',
    how: [<>Open <L to="/media">Media</L> and choose your files. MP3 for sound, MP4 or WEBM for video, PNG, JPG or GIF for images.</>, <>Press upload and wait for it to finish.</>, <>Use the files in alerts, channel point rewards and walk-ons.</>],
  },
  {
    title: 'Set up your alerts', icon: 'fa-bell',
    intro: 'Alerts pop up on stream when someone follows, subscribes, cheers or raids.',
    how: [<>Open <L to="/alerts">Alerts</L> and pick the event you want, such as Follow.</>, <>Choose an image and a sound. Upload one, or pick from your library.</>, <>Save it, then add your alerts to OBS (next step).</>],
  },
  {
    title: 'Add your overlays to OBS', icon: 'fa-layer-group',
    intro: 'Overlays are what put your alerts and extras on screen.',
    how: [<>For your alerts, open <L to="/alerts">Alerts</L> and copy the link under <b>OBS browser source</b>.</>, <>For anything else, open <L to="/overlays">Overlays</L> and copy its link. You will find Media Player, VOD Music, Chat, Stream ending credits and more there.</>, <>In OBS, add a <b>Browser</b> source for each overlay and paste its link.</>, <>Keep the links private. They contain your channel key.</>],
  },
]

function MakeModButton({ disabled }: { disabled: boolean }) {
  const [mod, setMod] = useState<boolean | null>(null)
  const [busy, setBusy] = useState(false)
  const [err, setErr] = useState('')
  useEffect(() => {
    if (disabled) return
    let live = true
    fetchBotMod().then((r) => { if (live && r.success) setMod(r.is_mod ?? null) }).catch(() => { /* unknown: button stays available */ })
    return () => { live = false }
  }, [disabled])
  async function add() {
    setBusy(true); setErr('')
    try {
      const r = await makeBotMod()
      if (r.success) setMod(true); else setErr(r.message || 'Could not add the bot. Use /mod BotOfTheSpecter in chat instead.')
    } catch { setErr('Could not reach the dashboard. Try again.') } finally { setBusy(false) }
  }
  if (mod) return <span className="pill pill-ok"><i className="fa-solid fa-check" /> BotOfTheSpecter is a moderator</span>
  return (
    <>
      <button className="btn sm-btn" disabled={busy || disabled} onClick={add}>
        <i className={busy ? 'fa-solid fa-spinner fa-spin' : 'fa-solid fa-user-shield'} /> Make BotOfTheSpecter a Moderator
      </button>
      {err && <span className="welcome-err" role="alert">{err}</span>}
    </>
  )
}

export default function WelcomeGuide({ me }: { me: Me }) {
  const [show, setShow] = useState(false)
  const admin = !!me.is_admin

  useEffect(() => {
    if (me.is_demo || me.acting_as || guideDismissedNow()) return
    // Admins preview the guide on every sign-in while it is being built; the saved choice is ignored for them.
    if (admin) { setShow(true); return }
    // The server decides: a new channel whose bot has never run gets it, and it stays until dismissed for good.
    let live = true
    fetchOnboarding().then((o) => { if (live && o.show) setShow(true) }).catch(() => { /* unknown: no card */ })
    return () => { live = false }
  }, [me.is_demo, me.acting_as, admin])

  if (!show) return null
  const name = me.display_name || me.username
  return (
    <section className="card welcome" aria-labelledby="welcome-h">
      <div className="welcome-head">
        <div>
          <h2 id="welcome-h"><i className="fa-solid fa-hand-sparkles" /> Welcome to BotOfTheSpecter{name ? `, ${name}` : ''}!</h2>
          {admin && <span className="pill pill-warn">Admin preview: other users see this once, from their first visit until they dismiss it</span>}
          <p className="muted">Six short steps get the bot into your chat and onto your stream.</p>
        </div>
        <div className="welcome-dismiss">
          <button className="ghost sm" onClick={() => { dismissGuideNow(); setShow(false) }}>Hide for now</button>
          {!admin && <button className="ghost sm" onClick={() => { dismissGuideForever().catch(() => { /* hidden now; it may return next visit */ }); setShow(false) }}>Don't show again</button>}
        </div>
      </div>
      <ol className="welcome-steps">
        {STEPS.map((s, i) => (
          <li key={s.title}>
            <span className="welcome-num">{i + 1}</span>
            <div className="welcome-body">
              <b><i className={`fa-solid ${s.icon}`} /> {s.title}</b>
              <span className="welcome-intro">{s.intro}</span>
              <ol className="welcome-how">{s.how.map((h, j) => <li key={j}>{h}</li>)}</ol>
              {s.action === 'mod' && <MakeModButton disabled={!!me.is_demo || !!me.acting_as} />}
            </div>
          </li>
        ))}
      </ol>
      <p className="welcome-foot muted">"Hide for now" brings this back next time you sign in. "Don't show again" removes it for good. Stuck? <a href="https://botofthespecter.com/sso.php?target=support" target="_blank" rel="noopener">Open support</a>.</p>
    </section>
  )
}
