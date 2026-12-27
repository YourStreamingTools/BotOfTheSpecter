import { useEffect, useState } from 'react'
import { fetchFreeGames, type FreeGame } from '../api'
import { formatGameDate } from '../format'
import { Empty, Loading } from '../ui'

const SHOPS: Record<string, string> = { epic: 'Epic Games', gog: 'GOG', steam: 'Steam', humble: 'Humble', itch: 'itch.io', ubisoft: 'Ubisoft', origin: 'EA', prime: 'Prime Gaming' }
const shop = (g: FreeGame) => SHOPS[(g.game_org || '').toLowerCase()] || g.game_org || ''
const short = (s: string | undefined, max: number) => !s ? '' : s.length <= max ? s : s.slice(0, s.lastIndexOf(' ', max)) + '...'
const safe = (url?: string) => /^https?:\/\//i.test(url || '') ? url : undefined

// The API sends "Was $27.99"
function Price({ game }: { game: FreeGame }) {
  const was = (game.game_price || '').match(/^was\s+(.+)$/i)
  return was ? <s>{was[1]}</s> : <>{game.game_price}</>
}

export function GameCard({ game }: { game: FreeGame }) {
  return (
    <article className="m-card m-game">
      {game.game_thumbnail && <img src={game.game_thumbnail} alt="" loading="lazy" />}
      <div>
        <h3>{game.game_title}</h3>
        <p>{short(game.game_description, 110)}</p>
        <footer><span>{shop(game)} <Price game={game} /></span>{safe(game.game_url) && <a href={safe(game.game_url)} target="_blank" rel="noopener noreferrer">Get it free</a>}</footer>
      </div>
    </article>
  )
}

export default function FreeGamesPage() {
  const [games, setGames] = useState<FreeGame[] | null>(null)
  const [failed, setFailed] = useState(false)
  useEffect(() => {
    document.title = 'Free games - BotOfTheSpecter Members'
    fetchFreeGames().then((r) => { if (!r.ok) throw new Error(); setGames(r.games || []) }).catch(() => setFailed(true))
  }, [])

  const newest = games?.[0]
  return (
    <div className="m-wrap">
      <div className="m-page-head"><h1>Free games</h1><p>Games you can claim and keep. The bot posts the newest one in chat too.</p></div>
      {failed ? <Empty icon="fa-triangle-exclamation" title="The games did not load" back={false}>Refresh the page to try again.</Empty>
        : !games ? <Loading />
          : !newest ? <Empty icon="fa-gamepad" title="No free games right now" back={false}>New ones show up here as soon as they are announced.</Empty>
            : <>
              <article className="m-card m-newest">
                {newest.game_thumbnail && <img src={newest.game_thumbnail} alt="" />}
                <div>
                  <p className="m-newest-tag">Newest free game</p>
                  <h2>{newest.game_title}</h2>
                  <p className="m-muted">{short(newest.game_description, 320)}</p>
                  <p><strong>Free on {shop(newest)}</strong> <span className="m-muted"><Price game={newest} /></span></p>
                  <div className="m-newest-end">
                    {safe(newest.game_url) && <a className="m-btn" href={safe(newest.game_url)} target="_blank" rel="noopener noreferrer"><i className="fa-solid fa-arrow-up-right-from-square" aria-hidden="true" /> Get it free</a>}
                    <span className="m-muted">Posted {formatGameDate(newest.received_at)}</span>
                  </div>
                </div>
              </article>
              <div className="m-games">{games.slice(1).map((g) => <GameCard key={g.game_title + g.received_at} game={g} />)}</div>
            </>}
    </div>
  )
}
