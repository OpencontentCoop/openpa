<?php /*

[Event]
# Per impedire l'indicizzazione dei file scaricati con content/download attivare la seguente regola
#Listeners[]=content/download@OpenPADownloadFilter::addXRobotsTagHeader
Listeners[]=cluster/loadMetadata@OpenPADFSFileHandlerDFSDispatcher::loadMetadata
# ETag e Last-Modified veri sulle pagine (openpa.ini [HttpCacheValidators])
Listeners[]=content/view@OpenPAHttpCacheValidators::onContentView
Listeners[]=response/output@OpenPAHttpCacheValidators::onResponseOutput
# Scadenza breve di home e pagine di sezione (openpa.ini [FrontpageCacheTtl])
Listeners[]=content/view@OpenPAFrontpageCacheTtl::onContentView
Listeners[]=content/pre_rendering@OpenPAFrontpageCacheTtl::onContentPreRendering
Listeners[]=response/output@OpenPAFrontpageCacheTtl::onResponseOutput


[Cache]
CacheItems[]=openpamenu
CacheItems[]=openpadynamicini
CacheItems[]=openpacontextdata
CacheItems[]=openpaorganigramma
CacheItems[]=openpasitemap

[Cache_openpamenu]
name=OpenPA Menu cache
id=openpamenu
tags[]=openpa
path=openpa/menu
isClustered=true

[Cache_openpadynamicini]
name=OpenPA Configurazioni di visualizzazione
id=openpaini
tags[]=openpa
path=openpa/ini
class=OpenPAINI
isClustered=true

[Cache_openpacontextdata]
name=OpenPA Pagedata cache
id=openpacontextdata
tags[]=openpa
class=OpenPAPageData
path=openpa/pagedata
isClustered=true

[Cache_openpaorganigramma]
name=OpenPA Organigramma
id=openpaorganigramma
tags[]=openpa
class=OpenPAOrganigrammaTools
path=openpa/organigramma
isClustered=true

[Cache_openpasitemap]
name=OpenPA Sitemap
id=openpasitemap
tags[]=openpa
class=OpenPASitemapBuilder
path=openpa_sitemap
isClustered=true

[RoleSettings]
PolicyOmitList[]=openpa/classdefinition
PolicyOmitList[]=openpa/calendar
PolicyOmitList[]=openpa/object
PolicyOmitList[]=openpa/data
PolicyOmitList[]=openpa/signup
PolicyOmitList[]=openpa/cookie
PolicyOmitList[]=robots.txt
PolicyOmitList[]=openpa/loadwt
PolicyOmitList[]=openpa/changestatedefinition
PolicyOmitList[]=openpa/changesectiondefinition
PolicyOmitList[]=sitemap.xml
PolicyOmitList[]=logo

[RegionalSettings]
TranslationExtensions[]=openpa

[TemplateSettings]
ExtensionAutoloadPath[]=openpa

*/ ?>
