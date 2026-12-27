import { computed, ref, watch, type Ref } from 'vue'

// true se il form è stato modificato da quando la modale si è aperta, o dall'ultimo salvataggio che la
// lascia aperta (`saves`: contatore da incrementare dopo aver ripulito il form).
export function useFormDirty(form: Ref<unknown>, open: Ref<boolean>, saves: Ref<number> = ref(0)) {
  const snapshot = ref('')
  watch([open, saves], ([v]) => {
    if (v) snapshot.value = JSON.stringify(form.value)
  })
  return computed(() => open.value && JSON.stringify(form.value) !== snapshot.value)
}
