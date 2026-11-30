import { useI18n } from '../../core/context'
import type { McpState } from '../../core/types'
import { SettingText } from '../SettingHelp'
import { useSlots } from '../slots/useSlots'
import type { McpForm } from './McpFormContext'

/**
 * The MCP server's on/off card. Overview and Settings draw the same one, so
 * the two read as one setting.
 */
export default function ServerSwitch({ form }: { form: McpForm }) {
  const { __ } = useI18n()
  const { Switch } = useSlots()
  const state = form.state as McpState
  const forcedOff = !!state.forced_off?.mcp
  const checked = !!form.draft?.enabled && !forcedOff

  return (
    <section className="aikit-card">
      <div className="aikit-card__body">
        <div className="aikit-row">
          <SettingText
            label={__('MCP server')}
            headingClass="aikit-mcp__h3"
            help={__('Lets AI apps you approve use the tools allowed on the Tools tab. Off: the endpoint does not exist.')}
            note={forcedOff ? __('Turned off for this site by a constant or filter.') : undefined}
          />
          <Switch checked={checked} disabled={forcedOff} aria-label={__('MCP server')} onChange={enabled => form.update({ enabled })} />
        </div>
      </div>
    </section>
  )
}
