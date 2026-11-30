import { createContext, useCallback, useContext, useId, useState, type ReactNode } from 'react'
import { useBootstrap, useI18n } from '../core/context'
import { useSlots } from './slots/useSlots'

/**
 * The settings screens open in a short form for people new to AI: the few
 * settings needed to get going, everything else behind "Show advanced
 * settings". The choice is kept per screen in the browser.
 *
 * Cards used outside a screen (no provider) show everything, as before.
 */
const AdvancedContext = createContext<boolean>(true)

export function AdvancedSettingsProvider({ advanced, children }: { advanced: boolean, children: ReactNode }) {
  return <AdvancedContext.Provider value={advanced}>{children}</AdvancedContext.Provider>
}

/** Whether the advanced settings are shown on this screen. */
export function useAdvancedSettings(): boolean {
  return useContext(AdvancedContext)
}

function storageKey(slug: string, screen: string): string {
  return `aikit:${slug || 'plugin'}:advanced:${screen}`
}

function readStored(key: string): boolean {
  try {
    return window.localStorage.getItem(key) === '1'
  } catch {
    // Storage blocked (privacy mode, sandboxed frame): start in the short form.
    return false
  }
}

/**
 * The stored choice for one screen and its setter. `enabled` false (the host
 * opted out of the short form) always answers true.
 */
export function useAdvancedPreference(screen: string, enabled = true): [boolean, (on: boolean) => void] {
  const { slug } = useBootstrap()
  const key = storageKey(slug, screen)
  const [stored, setStored] = useState(() => readStored(key))

  const set = useCallback((on: boolean) => {
    setStored(on)
    try {
      if (on) window.localStorage.setItem(key, '1')
      else window.localStorage.removeItem(key)
    } catch {
      // Not kept; the screen still switches.
    }
  }, [key])

  return [!enabled || stored, set]
}

/** The "Show advanced settings" switch in a screen's header. */
export function AdvancedSettingsToggle({ checked, onChange }: { checked: boolean, onChange: (on: boolean) => void }) {
  const { __ } = useI18n()
  const { Switch } = useSlots()
  const id = useId()
  return (
    <span className="aikit-advanced-toggle">
      <label htmlFor={id}>{__('Show advanced settings')}</label>
      <Switch id={id} checked={checked} aria-label={__('Show advanced settings')} onChange={onChange} />
    </span>
  )
}
