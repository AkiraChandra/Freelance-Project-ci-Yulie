import defaultTheme from 'tailwindcss/defaultTheme';
import forms from '@tailwindcss/forms';

/** @type {import('tailwindcss').Config} */
export default {
    darkMode: 'class',
    content: [
        './vendor/laravel/framework/src/Illuminate/Pagination/resources/views/*.blade.php',
        './resources/views/**/*.blade.php',
        './resources/js/**/*.js',
    ],

    theme: {
        extend: {
            colors: {
                primary: '#00685f',
                'primary-container': '#008378',
                secondary: '#006c49',
                tertiary: '#924628',
                surface: '#f8f9ff',
                'surface-variant': '#d5e3fc',
                background: '#f8f9ff',
                'on-background': '#0d1c2e',
                'on-surface': '#0d1c2e',
                'on-surface-variant': '#3d4947',
                error: '#ba1a1a',
                'on-error': '#ffffff',
            },
            fontFamily: {
                sans: ['Plus Jakarta Sans', ...defaultTheme.fontFamily.sans],
                display: ['Plus Jakarta Sans', 'Inter', 'sans-serif'],
            },
        },
    },

    plugins: [forms],
};
