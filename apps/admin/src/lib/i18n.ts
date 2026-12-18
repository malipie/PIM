import i18n from 'i18next';
import LanguageDetector from 'i18next-browser-languagedetector';
import { initReactI18next } from 'react-i18next';

import en from '@/locales/en.json';
import pl from '@/locales/pl.json';

export const defaultLoginLanguage =
  window.location.hostname === 'purles.app.harmonpim.pl' ? 'pl' : undefined;

i18n.on('languageChanged', (language) => {
  document.documentElement.lang = language;
});

void i18n
  .use(LanguageDetector)
  .use(initReactI18next)
  .init({
    fallbackLng: 'pl',
    supportedLngs: ['pl', 'en'],
    // The old key also contained automatic selections based on browser language.
    detection: defaultLoginLanguage
      ? { order: ['querystring', 'localStorage'], lookupLocalStorage: 'pimUiLanguage' }
      : undefined,
    interpolation: { escapeValue: false },
    resources: {
      pl: { translation: pl },
      en: { translation: en },
    },
  });

export default i18n;
