import { createContext, useCallback, useContext, useState, type ReactNode } from 'react'
import { useBootstrap, useI18n } from '../core/context'
import { useSlots } from './slots/useSlots'

/**
 * The settings screens open in a short form for people new to AI: the few
 * settings needed to get going, everything else behind "Show advanced
 * settings" at the foot of the screen. The choice is kept per screen in the
 * browser.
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

/**
 * "Show advanced settings" / "Hide advanced settings" at the foot of a screen:
 * a quiet text button, so it reads as more of the same page, not a setting.
 */
export function AdvancedSettingsToggle({ checked, onChange }: { checked: boolean, onChange: (on: boolean) => void }) {
  const { __ } = useI18n()
  const { Button, Icon } = useSlots()
  return (
    <div className="aikit-advanced-toggle">
      <Button variant="ghost" size="sm" aria-expanded={checked} onClick={() => onChange(!checked)}>
        {checked ? __('Hide advanced settings') : __('Show advanced settings')}
        <Icon name="chevron-down" size={14} className={checked ? 'aikit-advanced-toggle__chevron--open' : undefined} />
      </Button>
    </div>
  )
}
