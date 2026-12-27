import { describe, expect, it } from 'vitest'
import { nextTick, ref } from 'vue'
import { useFormDirty } from './useFormDirty'

describe('useFormDirty', () => {
  it('dopo un salvataggio che lascia aperta la modale il form torna pulito', async () => {
    const form = ref({ amount: '' })
    const open = ref(false)
    const saves = ref(0)
    const dirty = useFormDirty(form, open, saves)

    open.value = true
    await nextTick()
    form.value.amount = '10'
    expect(dirty.value).toBe(true)

    form.value.amount = '5'
    saves.value++
    await nextTick()
    expect(dirty.value).toBe(false)
  })
})
