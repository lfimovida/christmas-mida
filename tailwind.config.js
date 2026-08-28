import defaultTheme from "tailwindcss/defaultTheme";
import forms from "@tailwindcss/forms";

/** @type {import('tailwindcss').Config} */
export default {
    darkMode: ["class"],
    content: [
        "./vendor/laravel/framework/src/Illuminate/Pagination/resources/views/*.blade.php",
        "./storage/framework/views/*.php",
        "./resources/views/**/*.blade.php",
        "./resources/js/**/*.jsx",
        // Plain .js too. Class strings live in .js helpers as well as in
        // components — `Components/ProcessManagement/dateTimeInput.js` holds the
        // whole LF-1089 rule, and while this glob said `.jsx` only, Tailwind
        // never saw those class names, never emitted the CSS, and the feature
        // was inert in every build: the class was on the element and the
        // `::-webkit-calendar-picker-indicator` rule simply did not exist, so
        // the native black icon stayed next to the designed one.
        "./resources/js/**/*.js",
    ],

    theme: {
    	extend: {
    		fontFamily: {
    			sans: [
    				'BwModelica',
                    ...defaultTheme.fontFamily.sans
                ]
    		},
    		colors: {
    			// Design Tokens - Cores Semânticas (use estas para novo código)
                primary: {
                    DEFAULT: '#333333',
                    hover: '#404040',
                    light: '#F5F5F5',
                },
                secondary: {
                    DEFAULT: '#E6E6E6',
                    hover: '#D4D4D4',
                    light: '#F0F0F0',
                },
    			accent: {
    				DEFAULT: '#EAB849',
    				hover: '#D4A43F',
    				light: '#F8E9B8',
    			},
    			neutral: {
    				900: '#212121',
    				800: '#333333',
    				700: '#4A4A4A',
    				600: '#616161',
    				500: '#787878',
    				400: '#9E9E9E',
    				300: '#BDBDBD',
    				200: '#D4D4D4',
    				100: '#E6E6E6',
    				50: '#F5F5F5',
    			},
    			white: '#FFFFFF',
    			success: '#00FF00',
    			warning: '#FE690A',
    			error: '#FF0000',
    		},
    		boxShadow: {
    			right: '10px 0 15px -3px rgba(0, 0, 0, 0.1)',
    			below: '0 10px 15px -3px rgba(0, 0, 0, 0.1)'
    		},
    		borderRadius: {
    			lg: 'var(--radius)',
    			md: 'calc(var(--radius) - 2px)',
    			sm: 'calc(var(--radius) - 4px)'
    		}
    	}
    },

    plugins: [forms, require("tailwindcss-animate")],
};
