<?php /*
[CronjobSettings]
ExtensionDirectories[]=openpa

Scripts[]=change_section.php
#Scripts[]=generate_menu.php

[CronjobPart-rss]
Scripts[]=rssimport.php

[CronjobPart-frequent]
Scripts[]=ezflowupdate.php
Scripts[]=index_pending.php
Scripts[]=update_class_pending.php

# Solo a mano: home e pagine di sezione scadono da sole (openpa.ini [FrontpageCacheTtl])
[CronjobPart-clearfrontpages]
Scripts[]=clear_frontpages_cache.php

[CronjobPart-changesection]
Scripts[]=change_section.php
Scripts[]=change_state.php

[CronjobPart-changestate]
Scripts[]=change_state.php

[CronjobPart-generatemenu]
Scripts[]=generate_menu.php

[CronjobPart-rename]
Scripts[]=rename_object.php

[CronjobPart-cjw_newsletter]
Scripts[]=check_bounce.php

[CronjobPart-check_bounce]
Scripts[]=check_bounce.php

*/ ?>
