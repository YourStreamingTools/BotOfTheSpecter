import { useEffect, useState } from 'react'
import './index.css'
import { fetchSession, loginUrl, type MembersSession } from './api'
import { applyTheme, readTheme, type ThemeName } from './theme'
import { Avatar, ChannelSearch } from './ui'
import SearchPage from './pages/SearchPage'
import ChannelPage from './pages/ChannelPage'
import FreeGamesPage from './pages/FreeGamesPage'
import StorePage from './pages/StorePage'

type View = { name: 'search' } | { name: 'freegames' } | { name: 'channel'; user: string; builtin: boolean } | { name: 'store'; user: string }

// The server only sends this app for the pages in members/includes/routes.php
function currentView(): View {
  const [user, page] = window.location.pathname.split('/').filter(Boolean)
  if (!user || user === 'index.php' || user === 'app') return { name: 'search' }
  if (user === 'freegames.php') return { name: 'freegames' }
  if (page?.toLowerCase() === 'store') return { name: 'store', user: user.toLowerCase() }
  // /{channel}/commands is the built-in command list that !commands links to in chat
  return { name: 'channel', user: user.toLowerCase(), builtin: page?.toLowerCase() === 'commands' }
}

const NAV = [
  { href: '/', label: 'Channels', view: 'search' },
  { href: '/freegames.php', label: 'Free games', view: 'freegames' },
  { href: 'https://dashboard.botofthespecter.com/', label: 'Dashboard', view: '' },
  { href: 'https://support.botofthespecter.com/', label: 'Support', view: '' },
]

export default function App() {
  const [view] = useState(currentView)
  const [session, setSession] = useState<MembersSession | null>(null)
  const [theme, setTheme] = useState<ThemeName>(readTheme)

  useEffect(() => applyTheme(theme, false), [theme])
  useEffect(() => { fetchSession().then(setSession).catch(() => setSession(null)) }, [])

  const next = theme === 'light' ? 'dark' : 'light'
  const name = session?.display_name || session?.username || ''

  return (
    <div className="m-app">
      <header className="m-top">
        <div className="m-top-in">
          <a href="/" className="m-brand"><span className="m-logo"><img src="https://cdn.botofthespecter.com/logo.png" alt="" /></span><span><span className="m-brand-long">BotOfTheSpecter </span>Members</span></a>
          <nav aria-label="Main">
            {NAV.map((n) => <a key={n.label} href={n.href} className={n.view === view.name ? 'on' : ''} aria-current={n.view === view.name ? 'page' : undefined}>{n.label}</a>)}
          </nav>
          <div className="m-top-end">
            {view.name !== 'search' && <ChannelSearch />}
            <button type="button" className="m-icon-btn" aria-label={`Switch to ${next} theme`} title={`Switch to ${next} theme`} onClick={() => { applyTheme(next, true); setTheme(next) }}>
              <i className={'fa-solid ' + (theme === 'light' ? 'fa-moon' : 'fa-sun')} aria-hidden="true" />
            </button>
            {session?.logged_in
              ? <div className="m-account"><Avatar src={session.profile_image} name={name} size={32} /><span className="m-account-name">{name}</span><a href="/logout.php">Log out</a></div>
              : <a href={loginUrl()} className="m-btn m-btn-quiet">Log in</a>}
          </div>
        </div>
      </header>
      <main className="m-main">
        {view.name === 'search' && <SearchPage />}
        {view.name === 'freegames' && <FreeGamesPage />}
        {view.name === 'channel' && <ChannelPage username={view.user} builtin={view.builtin} />}
        {view.name === 'store' && <StorePage channel={view.user} />}
      </main>
      <footer className="m-foot">&copy; 2023&ndash;{new Date().getFullYear()} BotOfTheSpecter. All rights reserved.</footer>
    </div>
  )
}
