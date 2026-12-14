/**
 * App › Akış (tanımın `app`'i): kısayol. Paylaşım, beğeni ve yorum sitedeki Akış sayfasında; bu sayfa kişiyi oraya,
 * app'in dilindeki site köküne (`body[data-home]`: `/`, `/en/`) göre götürür. Geri tuşu app'e döner (replace).
 */
export function socialFeed(segment) {
    return {
        url: '',

        init() {
            const home = document.body?.dataset.home || '/';
            this.url = `${home.replace(/\/$/, '')}/${segment}/`;
            window.location.replace(this.url);
        },
    };
}
