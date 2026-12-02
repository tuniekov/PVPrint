<template>
  <div class="print-button-wrapper" ref="printWrapperRef">
    <InputGroup>
      <template v-if="compact">
        <button
          type="button"
          class="tan-action-btn p-button-secondary"
          :title="printerLabel"
          :disabled="printing"
          @click="handlePrintClick"
        ><i class="pi pi-print"></i></button>
        <button
          type="button"
          class="tan-action-btn p-button-secondary"
          :disabled="printing"
          @click.stop="toggleMenu"
        ><i class="pi pi-chevron-down"></i></button>
      </template>
      <template v-else>
        <!-- Печать и выбор принтера — нейтральные: это выгрузка, а не главное
             действие страницы. Акцент оставлен тому, ради чего на страницу
             пришли (сохранить, вставить строку). -->
        <Button
          :label="printerLabel"
          icon="pi pi-print"
          severity="secondary"
          @click="handlePrintClick"
          :disabled="printing"
          :loading="printing"
        />
        <Button
          icon="pi pi-chevron-down"
          severity="secondary"
          @click.stop="toggleMenu"
          :disabled="printing"
        />
      </template>
    </InputGroup>

    <!-- Меню телепортируется в body, чтобы не обрезаться overflow:hidden родителей (например ячейкой таблицы). -->
    <Teleport to="body">
    <div v-if="showMenu" ref="printMenuRef" class="print-menu print-menu-teleported" :style="menuStyle" v-click-outside="closeMenu">
      <div class="menu-section">
        <h4>Выбор принтера</h4>
        <div class="printer-list">
          <div 
            v-for="printer in filteredPrinters" 
            :key="printer.id"
            class="printer-item"
            :class="{ active: selectedPrinter?.id === printer.id }"
            @click="selectPrinter(printer)"
          >
            <i class="pi pi-print"></i>
            <div class="printer-info">
              <span class="printer-short-name">{{ printer.short_name }}</span>
              <span class="printer-full-name">{{ printer.name }}</span>
            </div>
            <i v-if="selectedPrinter?.id === printer.id" class="pi pi-check"></i>
            <span v-if="isDefaultPrinter(printer.id)" class="printer-badge default-badge" title="По умолчанию">★</span>
            <span v-if="isPagePrinter(printer.id)" class="printer-badge page-badge" title="Для этой страницы">●</span>
          </div>
          <div v-if="filteredPrinters.length === 0" class="no-printers">
            Нет доступных принтеров
          </div>
        </div>
      </div>
      
      <div class="menu-section">
        <h4>Параметры печати</h4>
        
        <div class="param-group">
          <label>Формат:</label>
          <select v-model="printOptions.format">
            <option value="A4">A4</option>
            <option value="A3">A3</option>
            <option value="Letter">Letter</option>
            <option value="Legal">Legal</option>
          </select>
        </div>
        
        <div class="param-group">
          <label>Ориентация:</label>
          <select v-model="printOptions.orientation">
            <option value="auto">Авто (по ширине таблицы)</option>
            <option value="portrait">Книжная</option>
            <option value="landscape">Альбомная</option>
          </select>
        </div>
        
        <div class="param-group">
          <label>Копий:</label>
          <input 
            type="number" 
            v-model.number="printOptions.copies" 
            min="1" 
            max="99"
          >
        </div>
        
        <div class="param-group checkbox-group">
          <label>
            <input 
              type="checkbox" 
              v-model="saveAsDefault"
            >
            Сохранить как по умолчанию
          </label>
        </div>
        
        <div class="param-group checkbox-group" v-if="pageKey">
          <label>
            <input
              type="checkbox"
              v-model="saveForPage"
            >
            Сохранить для этой страницы
          </label>
        </div>
      </div>
    </div>
    </Teleport>
  </div>
</template>

<script setup>
import { ref, computed, onMounted, watch, nextTick } from 'vue'
import html2pdf from 'html2pdf.js'
import { Button, InputGroup } from 'pvtables/dist/pvtables'

// Получаем зависимости из глобального объекта, предоставленного ComponentLoader
const { useNotifications, apiCtor } = window.PVTablesAPI || {}

if (!useNotifications || !apiCtor) {
  console.error('PVTablesAPI не найден. Убедитесь, что библиотека PVTables загружена.')
}

const props = defineProps({
  // HTML контент для печати (можно передать извне)
  htmlContent: {
    type: String,
    default: ''
  },
  // Ключ страницы для сохранения настроек
  pageKey: {
    type: String,
    default: ''
  },
  // Callback для получения HTML если не передан напрямую
  getHtmlContent: {
    type: Function,
    default: null
  },
  // Кастомная функция для печати (получает printer и options)
  customPrintHandler: {
    type: Function,
    default: null
  },
  // Фильтр по ID групп принтеров
  group_ids: {
    type: Array,
    default: () => []
  },
  // Фильтр по ID серверов
  server_ids: {
    type: Array,
    default: () => []
  },
  // Компактный режим — только иконка принтера, без подписи (например, в строке таблицы).
  compact: {
    type: Boolean,
    default: false
  }
})

const emit = defineEmits(['print-start', 'print-success', 'print-error'])

const { notify } = useNotifications()

// Экспортируем функцию generatePDF для использования в customPrintHandler
const generatePDF = async (html, options = {}) => {
  try {
    // Генерация имени файла с pageKey
    const timestamp = new Date().toISOString().slice(0, 10)
    const filename = options.pageKey || props.pageKey
      ? `${options.pageKey || props.pageKey}_${timestamp}.pdf`
      : `document_${timestamp}.pdf`
    
    const pdfOptions = options.printOptions || printOptions.value

    // Виртуальный HTML-принтер: форма открывается страницей — печать штатным диалогом браузера (Ctrl+P, лист и поля —
    // из @page формы), код — Ctrl+U. PDF не собираем
    if (selectedPrinter.value?.short_name === 'html') {
      const url = URL.createObjectURL(new Blob([html], { type: 'text/html;charset=utf-8' }))
      window.open(url, '_blank')
      setTimeout(() => URL.revokeObjectURL(url), 600000)
      return { success: true, message: 'Форма открыта в новой вкладке: печать — Ctrl+P, код — Ctrl+U' }
    }

    // Сначала — принт-сервер (тот же Chrome, что при прямой печати: PDF и бумага одинаковые, текст векторный).
    // Нет сервера или старый без /pdf — собираем в браузере (html2pdf), как раньше
    try {
      const r = await api_pvPrinter.action('pvprint/pdf', { html, options: { format: pdfOptions.format, orientation: pdfOptions.orientation } })
      if (r?.success && r.data?.pdf) {
        const bin = atob(r.data.pdf)
        const bytes = new Uint8Array(bin.length)
        for (let i = 0; i < bin.length; i++) bytes[i] = bin.charCodeAt(i)
        const url = URL.createObjectURL(new Blob([bytes], { type: 'application/pdf' }))
        window.open(url, '_blank')
        setTimeout(() => URL.revokeObjectURL(url), 60000)
        return { success: true, filename, message: 'PDF создан и открыт в новой вкладке' }
      }
    } catch (e) { /* принт-сервер недоступен — ниже html2pdf */ }

    // Настройки для html2pdf (запасной путь). Ориентацию «auto» решила вёрстка (@page) — берём её из HTML
    const cssLandscape = /@page\s*\{[^}]*landscape/i.test(html)
    const orientation = pdfOptions.orientation === 'auto' ? (cssLandscape ? 'landscape' : 'portrait') : pdfOptions.orientation
    const opt = {
      margin: [10, 10, 10, 10],
      filename: filename,
      image: { type: 'jpeg', quality: 0.98 },
      html2canvas: { scale: 2, useCORS: true },
      jsPDF: { 
        unit: 'mm', 
        format: pdfOptions.format.toLowerCase(),
        orientation
      },
      // строку таблицы не резать между листами
      pagebreak: { mode: ['css', 'legacy'], avoid: 'tr' }
    }
    
    // Генерация PDF и получение blob
    const pdfBlob = await html2pdf()
      .set(opt)
      .from(html)
      .output('blob')
    
    // Открыть в новой вкладке
    const url = URL.createObjectURL(pdfBlob)
    window.open(url, '_blank')
    
    // Очистка URL через 1 минуту
    setTimeout(() => URL.revokeObjectURL(url), 60000)
    
    return {
      success: true,
      filename: filename,
      message: 'PDF создан и открыт в новой вкладке'
    }
  } catch (error) {
    console.error('Ошибка генерации PDF:', error)
    throw new Error('Не удалось создать PDF: ' + error.message)
  }
}

// Экспортируем для использования извне
defineExpose({
  generatePDF
})

// API клиент для принтеров
const api_pvPrinter = apiCtor('pvPrinter')

// Refs
const printMenuRef = ref(null)
const menuStyle = ref({})
const printWrapperRef = ref(null)

// Состояние
const showMenu = ref(false)
const printers = ref([])
const selectedPrinter = ref(null)
const printing = ref(false)
const saveAsDefault = ref(false)
const saveForPage = ref(false)

// Параметры печати
const printOptions = ref({
  format: 'A4',
  orientation: 'portrait',
  copies: 1
})

// Вычисляемые свойства
const printerLabel = computed(() => {
  if (printing.value) return 'Печать...'
  if (!selectedPrinter.value) return 'Выберите принтер'
  return selectedPrinter.value.short_name
})

// Проверка на виртуальный принтер
const isVirtualPrinter = computed(() => {
  return selectedPrinter.value?.is_virtual === 1 || 
         selectedPrinter.value?.short_name === 'pdf'
})

// Фильтрованный список принтеров
const filteredPrinters = computed(() => {
  let filtered = printers.value
  
  // Фильтр по группам
  if (props.group_ids && props.group_ids.length > 0) {
    filtered = filtered.filter(printer => 
      props.group_ids.includes(Number(printer.group_id))
    )
  }
  
  // Фильтр по серверам
  if (props.server_ids && props.server_ids.length > 0) {
    filtered = filtered.filter(printer => 
      props.server_ids.includes(Number(printer.server_id))
    )
  }
  
  return filtered
})

// Позиционирование меню в пределах viewport.
// Меню телепортировано в body (position:fixed) — координаты считаем по trigger-кнопке.
const updateMenuPosition = async () => {
  await nextTick()
  const wrapper = printWrapperRef.value
  const menu    = printMenuRef.value
  if (!wrapper || !menu) return

  const trigger = wrapper.getBoundingClientRect()
  const menuRect = menu.getBoundingClientRect()
  const style = { position: 'fixed' }

  // Базово — под кнопкой, слева.
  let top  = trigger.bottom + 4
  let left = trigger.left

  // Не выходим за правый край.
  if (left + menuRect.width > window.innerWidth) {
    left = Math.max(4, trigger.right - menuRect.width)
  }
  // Не выходим за нижний — открываем вверх.
  if (top + menuRect.height > window.innerHeight && trigger.top - menuRect.height - 4 > 0) {
    top = trigger.top - menuRect.height - 4
  }

  style.top  = `${Math.round(top)}px`
  style.left = `${Math.round(left)}px`
  menuStyle.value = style
}

// Методы
const toggleMenu = (event) => {
  showMenu.value = !showMenu.value
  if (showMenu.value) {
    menuStyle.value = {}
    updateMenuPosition()
  }
}

const handlePrintClick = () => {
  console.log('handlePrintClick called, selectedPrinter:', selectedPrinter.value)
  // Если принтер не выбран, показываем меню выбора
  if (!selectedPrinter.value) {
    showMenu.value = true
    menuStyle.value = {}
    updateMenuPosition()
    notify('info', {
      detail: 'Выберите принтер для печати'
    })
    return
  }
  
  // Иначе выполняем печать
  handlePrint()
}

const closeMenu = () => {
  showMenu.value = false
}

const loadPrinters = async () => {
  try {
    const response = await api_pvPrinter.read({
      filters: {
        active: {
          value: 1,
          matchMode: 'equals'
        }
      }
    })
    
    if (response.success) {
      printers.value = response.data.rows || []

      // Загрузить сохраненные настройки и отметки принтеров
      loadSavedPrinterIds()
      loadSavedSettings()
    } else {
      notify('error', { 
        detail: response.message || 'Не удалось загрузить список принтеров'
      })
    }
  } catch (error) {
    console.error('Ошибка загрузки принтеров:', error)
    notify('error', { 
      detail: error.message || 'Не удалось загрузить список принтеров'
    })
  }
}

const loadSavedSettings = () => {
  // Попытка загрузить настройки для конкретной страницы
  if (props.pageKey) {
    const pageSettings = localStorage.getItem(`print_settings_${props.pageKey}`)
    if (pageSettings) {
      const settings = JSON.parse(pageSettings)
      applySettings(settings)
      saveForPage.value = true
      return
    }
  }

  // Загрузить настройки по умолчанию
  const defaultSettings = localStorage.getItem('print_settings_default')
  if (defaultSettings) {
    const settings = JSON.parse(defaultSettings)
    applySettings(settings)
    saveAsDefault.value = true
  }
}

const applySettings = (settings) => {
  if (settings.printerId) {
    const printer = printers.value.find(p => p.id === settings.printerId)
    if (printer) {
      selectedPrinter.value = printer
    }
  }
  
  if (settings.options) {
    printOptions.value = { ...printOptions.value, ...settings.options }
  }
}

// ID принтеров из localStorage для отметки в списке
const defaultPrinterId = ref(null)
const pagePrinterId = ref(null)

const isDefaultPrinter = (id) => defaultPrinterId.value === id
const isPagePrinter = (id) => pagePrinterId.value === id

const loadSavedPrinterIds = () => {
  const defaultSettings = localStorage.getItem('print_settings_default')
  if (defaultSettings) {
    defaultPrinterId.value = JSON.parse(defaultSettings).printerId || null
  }
  if (props.pageKey) {
    const pageSettings = localStorage.getItem(`print_settings_${props.pageKey}`)
    if (pageSettings) {
      pagePrinterId.value = JSON.parse(pageSettings).printerId || null
    }
  }
}

const selectPrinter = (printer) => {
  selectedPrinter.value = printer
  // Если галочки уже стоят — сразу сохраняем
  saveSettingsIfNeeded()
}

const saveSettingsIfNeeded = () => {
  if (!selectedPrinter.value) return
  const settings = {
    printerId: selectedPrinter.value.id,
    options: { ...printOptions.value }
  }

  if (saveAsDefault.value) {
    localStorage.setItem('print_settings_default', JSON.stringify(settings))
    defaultPrinterId.value = selectedPrinter.value.id
  }

  if (saveForPage.value && props.pageKey) {
    localStorage.setItem(`print_settings_${props.pageKey}`, JSON.stringify(settings))
    pagePrinterId.value = selectedPrinter.value.id
  }
}

const saveSettings = () => {
  saveSettingsIfNeeded()
}

const handlePrint = async () => {
  if (!selectedPrinter.value) {
    notify('warn', { 
      detail: 'Выберите принтер'
    })
    return
  }
  
  // Сохранить настройки если нужно
  if (saveAsDefault.value || saveForPage.value) {
    saveSettings()
  }
  
  printing.value = true
  emit('print-start')
  
  try {
    // Получить HTML контент
    let html = props.htmlContent
    if (!html && props.getHtmlContent) {
      html = await props.getHtmlContent()
    }
    
    // Если передан кастомный обработчик печати
    if (props.customPrintHandler) {
      const result = await props.customPrintHandler(
        selectedPrinter.value,
        printOptions.value
      )
      
      notify('success', { 
        detail: result?.message || `Отправлено на печать: ${selectedPrinter.value.short_name}`
      })
      
      emit('print-success', result)
      closeMenu()
      return
    }

    if (!html) {
      throw new Error('HTML контент не предоставлен')
    }
    
    // Проверка на виртуальный PDF принтер
    if (isVirtualPrinter.value) {
      const result = await generatePDF(html)
      
      notify('success', { 
        detail: result.message || 'PDF создан успешно'
      })
      
      emit('print-success', result)
      closeMenu()
      return
    }
    
    // Стандартная логика печати через printserver
    const response = await api_pvPrinter.action('pvprint/print', {
      html: html,
      printer_id: selectedPrinter.value.id,
      options: printOptions.value
    })
    
    if (response.success) {
      notify('success', { 
        detail: response.message || `Отправлено на печать: ${selectedPrinter.value.short_name}`
      })
      
      emit('print-success', response.data)
      closeMenu()
    } else {
      throw new Error(response.message || 'Ошибка печати')
    }
  } catch (error) {
    console.error('Ошибка печати:', error)
    notify('error', { 
      detail: error.message || 'Не удалось отправить на печать'
    })
    
    emit('print-error', error)
  } finally {
    printing.value = false
  }
}

// Директива для клика вне элемента
const vClickOutside = {
  mounted(el, binding) {
    el.clickOutsideEvent = (event) => {
      if (!(el === event.target || el.contains(event.target))) {
        binding.value()
      }
    }
    document.addEventListener('click', el.clickOutsideEvent)
  },
  unmounted(el) {
    document.removeEventListener('click', el.clickOutsideEvent)
  }
}

// Lifecycle
onMounted(() => {
  loadPrinters()
})

// При переключении галочки "по умолчанию" — сразу сохранять
watch(saveAsDefault, (val) => {
  if (val) saveSettingsIfNeeded()
})

// При переключении галочки "для страницы" — сразу сохранять
watch(saveForPage, (val) => {
  if (val) saveSettingsIfNeeded()
})

// При изменении параметров печати — сразу сохранять если галочки стоят
watch(printOptions, () => {
  saveSettingsIfNeeded()
}, { deep: true })

// Следить за изменением pageKey
watch(() => props.pageKey, () => {
  if (props.pageKey) {
    loadSavedSettings()
    loadSavedPrinterIds()
  }
})
</script>

<style scoped>
.print-button-wrapper {
  position: relative;
  display: inline-block;
}

/* tan-action-btn — копия определения из PVTables/TanTable.css.
   Нужна здесь т.к. CSS PVTables может не загрузиться до PrintButton (динамическая загрузка). */
.tan-action-btn {
  display: inline-flex; align-items: center; justify-content: center;
  width: var(--p-button-icon-only-width, 2rem); height: var(--p-button-icon-only-width, 2rem);
  padding: 0; box-sizing: border-box;
  border: 1px solid transparent; border-radius: var(--p-button-border-radius, 6px); cursor: pointer;
  background: transparent; color: var(--p-text-color, #374151);
  font-size: var(--p-button-icon-font-size, 1rem);
  transition: background .15s, color .15s, border-color .15s;
}
.tan-action-btn:hover { background: var(--p-surface-200, #e9ecef); }
.tan-action-btn:disabled { opacity: .55; cursor: default; }

.tan-action-btn.p-button-secondary {
  background: var(--gts-surface);
  color: var(--gts-ink-2);
  border-color: var(--gts-line-strong);
}
.tan-action-btn.p-button-secondary:hover {
  background: var(--gts-surface-2);
  color: var(--gts-ink);
  border-color: var(--gts-line-strong);
}

.print-menu {
  position: absolute;
  top: calc(100% + 4px);
  left: 0;
  right: auto;
  background: white;
  border: 1px solid #dee2e6;
  border-radius: 4px;
  box-shadow: 0 2px 8px rgba(0,0,0,0.15);
  min-width: 300px;
  max-width: 400px;
  z-index: 1000;
}

/* Телепортированный в body вариант — позиционируется fixed по координатам trigger button. */
.print-menu-teleported {
  position: fixed;
  top: 0;
  left: 0;
  z-index: 10000;
}

.menu-section {
  padding: 1rem;
  border-bottom: 1px solid #dee2e6;
}

.menu-section:last-child {
  border-bottom: none;
}

.menu-section h4 {
  margin: 0 0 0.75rem 0;
  font-size: 14px;
  font-weight: 600;
  color: #495057;
}

.printer-list {
  display: flex;
  flex-direction: column;
  gap: 0.25rem;
}

.printer-item {
  display: flex;
  align-items: center;
  gap: 0.5rem;
  padding: 0.5rem;
  border-radius: 4px;
  cursor: pointer;
  transition: background 0.2s;
}

.printer-item:hover {
  background: #f8f9fa;
}

.printer-item.active {
  background: #e7f3ff;
  color: #007bff;
}

.printer-item i:first-child {
  font-size: 16px;
}

.printer-info {
  flex: 1;
  display: flex;
  flex-direction: column;
  gap: 0.125rem;
}

.printer-short-name {
  font-size: 14px;
  font-weight: 500;
}

.printer-full-name {
  font-size: 11px;
  color: #6c757d;
  line-height: 1.2;
}

.printer-item.active .printer-full-name {
  color: #0056b3;
}

.printer-item i:last-child {
  color: #28a745;
}

.param-group {
  margin-bottom: 0.75rem;
}

.param-group:last-child {
  margin-bottom: 0;
}

.param-group label {
  display: block;
  margin-bottom: 0.25rem;
  font-size: 13px;
  font-weight: 500;
  color: #495057;
}

.param-group select,
.param-group input[type="number"] {
  width: 100%;
  padding: 0.375rem 0.75rem;
  font-size: 14px;
  border: 1px solid #ced4da;
  border-radius: 4px;
  transition: border-color 0.2s;
}

.param-group select:focus,
.param-group input[type="number"]:focus {
  outline: none;
  border-color: #007bff;
}

.checkbox-group label {
  display: flex;
  align-items: center;
  gap: 0.5rem;
  cursor: pointer;
  font-weight: normal;
}

.checkbox-group input[type="checkbox"] {
  width: auto;
  cursor: pointer;
}

.no-printers {
  padding: 1rem;
  text-align: center;
  color: #6c757d;
  font-size: 14px;
}

.printer-badge {
  font-size: 12px;
  margin-left: 2px;
}

.default-badge {
  color: #f59e0b;
}

.page-badge {
  color: #3b82f6;
}
</style>
