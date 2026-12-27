import { useEffect, useState } from 'react'
import { fetchFreeGames, type FreeGame } from '../api'
import { ChannelSearch } from '../ui'
import { GameCard } from './FreeGamesPage'

export default function SearchPage() {
  const [games, setGames] = useState<FreeGame[]>([])
  useEffect(() => { fetchFreeGames().then((r) => setGames((r.games || []).slice(0, 4))).catch(() => undefined) }, [])
  return (
    <>
      <section className="m-hero">
        <h1>Look up any channel</h1>
        <p>See its commands, leaderboards, quotes and point store. No login needed.</p>
        <ChannelSearch large />
      </section>
      {games.length > 0 && (
        <section className="m-wrap">
          <div className="m-row-head"><h2>Free games right now</h2><a href="/freegames.php">See all free games</a></div>
          <div className="m-games">{games.map((g) => <GameCard key={g.game_title + g.received_at} game={g} />)}</div>
        </section>
      )}
    </>
  )
}
