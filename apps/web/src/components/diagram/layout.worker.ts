// @ts-nocheck
import { calculateDiagramLayout } from './layout'

self.addEventListener('message', (event: MessageEvent) => {
  try {
    const layout = calculateDiagramLayout(event.data.input)
    self.postMessage({ layout })
  } catch (error) {
    self.postMessage({ error: error instanceof Error ? error.message : String(error) })
  }
})
