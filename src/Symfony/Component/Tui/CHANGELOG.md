CHANGELOG
=========

8.3
---

 * Add the `committedRegions` argument to `Tui`, `AbstractWidget::finalize()` and `AbstractWidget::transient()` to keep finished output in the scrollback of the terminal
 * Add `Tui::all()` to get the widgets added to the root container
 * Add `InputWidget::setPlaceholder()`, `setReadOnly()`, `setMaxLength()` and `setMasked()`, with their getters, and `InputWidget::getPrompt()`
 * Add `TextWidget::setTruncate()` to truncate or wrap the text after construction, and `TextWidget::setEllipsis()` to choose the ellipsis
 * Add a `group` key to the items of `SelectListWidget`, drawn as headings
 * Add `SelectListWidget::getItems()` and `SelectListWidget::getSelectedIndex()`
 * Add the `SteadyBlock`, `SteadyUnderline` and `SteadyBar` cases to `CursorShape` for a cursor that does not blink
 * Add the `heavy`, `dashed` and `dotted` border patterns, with their `border-heavy`, `border-dashed` and `border-dotted` utility classes
 * Make `EditorWidget` keep the column of the cursor when it moves up or down through shorter rows
 * Restore the title that the terminal had before `Terminal::setTitle()` when it stops
 * Break lines at zero-width spaces and soft hyphens, the latter drawn as a hyphen only where a line breaks
 * Add `InputWidget::setSuggestions()`, `getSuggestions()` and `getCompletion()` to complete the value while typing, with an `accept_suggestion` keybinding
 * Make `EditorWidget` scroll by rows instead of whole lines, so a line that wraps can be shown in part
 * Apply the color of the `::cursor` element to the cursor of the terminal
 * Add `AbstractWidget::setState()` and `AbstractWidget::hasState()` to define custom states matched by `:state()` selectors
 * Move the focus in the order of the widgets on the screen instead of the order they were added in
 * Add `EditorWidget::setPlaceholder()`, `setReadOnly()` and `setMaxLength()`, with their getters
 * Add `WidgetContext::renderWidgetAt()` so that `Tui::getWidgetRect()` knows where a widget draws its children, as it does now for `TabsWidget`, `CollapsibleWidget` and the submenus of `SettingsListWidget`
 * Add `FocusableInterface::setDisabled()` and `FocusableInterface::isDisabled()`, implemented by `FocusableTrait`, for widgets that the focus skips and that get no input, matched by `:disabled` selectors
 * Add `EditorWidget::setLineWrapping()` to scroll long lines sideways, and `EditorWidget::setFramed()` to remove the borders, with their getters
 * Follow the line breaking rules for punctuation, small kana and no-break characters in Chinese, Japanese and Korean text
 * Make the links of `MarkdownWidget` clickable in terminals that support hyperlinks (OSC 8), also when they wrap
 * Go to the first and last items of `SelectListWidget` and `SettingsListWidget` with Home and End
 * Add undo and redo to `InputWidget`, with the `undo` and `redo` keybindings of `EditorWidget`
 * Show the focus of `TabsWidget` with reverse video on the active tab, readable on light and dark terminals
 * Make `KeyParser::decodePrintable()`, `Keybindings::getParser()`, `StringUtils::hasControlChars()`, `StringUtils::sanitizeUtf8()` and `StringUtils::stripControlBytes()` part of the public API, for custom widgets that read typed text

8.2
---

 * Add `TerminalInterface::setProgramStatus()` and `TerminalInterface::clearProgramStatus()` to report the status of the program and its tasks with the Program Status Protocol (OSC 7501)
 * Add `Tui::getWidgetRect()` to know where a widget was drawn, so pointer events can be placed
 * Add `CollapsibleWidget` for collapsible detail/summary panels
 * Add `AbstractWidget::off()` to remove listeners registered with `AbstractWidget::on()`
 * Add `AnsiUtils::walkCells()` to iterate the cells and escape sequences of a rendered line
 * Add `AnsiUtils::sliceToWidth()` to extract a fixed-width range of columns from a line
 * Add `AbstractWidget::postRender()` to post-process a widget's finished lines, chrome included
 * Make `LoopClock` part of the public API
 * Dispatch paste lifecycle events through the terminal event dispatcher
 * Add `AbstractWidget::attachChild()` and `AbstractWidget::detachChild()` to wire child widgets
 * Add multi-select support to `SelectListWidget`
 * Make `SelectListWidget` wrap option labels and descriptions in aligned columns, and vertically expandable
 * Add `TabsWidget`
 * Add `$multiselect` as the third argument of `SelectListWidget::__construct()`, moving `$keybindings` to fourth position
 * Add `KeyBindingWidget` to display the keybindings of the focused widget
 * Add the `super`, `hyper` and `meta` modifiers to key ids, and `Key::super()`
 * Make a key id naming an unknown modifier match nothing instead of the bare key
 * Make `Keybindings` throw an `InvalidArgumentException` for a key id that has no key, names an unknown modifier or an unknown key

8.1
---

 * Introduce the component as experimental
