<?php /* #?ini charset="utf-8"?

# The prompt panel of the layout editor (doc/layouts.md) is an add-on of the editor page (explayouts_ui_api 1.3.45 or
# later). The page asks expAiLayoutsPanel::editorAddOn() for every view: without the layout spec service, with
# Exponential Intelligence switched off or without a provider, or for a user without expai/layouts and
# explayouts_ui_api/edit, nothing of expai is loaded. An older explayouts_ui_api ignores the setting.
[App]
AddOns[]=expAiLayoutsPanel

*/ ?>
