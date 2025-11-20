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
    				DEFAULT: 'rgb(234, 184, 73)',
    				hover: 'rgb(212, 164, 63)',
    				light: 'rgb(248, 233, 184)',
    			},
    			secondary: {
    				DEFAULT: 'rgb(0, 164, 223)',
    				hover: 'rgb(46, 200, 255)',
    				light: 'rgb(184, 230, 245)',
    			},
    			accent: {
    				DEFAULT: 'rgb(254, 105, 10)',
    				hover: 'rgb(229, 90, 0)',
    				light: 'rgb(255, 131, 53)',
    			},
    			neutral: {
    				900: 'rgb(33, 33, 33)',
    				800: 'rgb(51, 51, 51)',
    				700: 'rgb(74, 74, 74)',
    				600: 'rgb(97, 97, 97)',
    				500: 'rgb(120, 120, 120)',
    				400: 'rgb(158, 158, 158)',
    				300: 'rgb(189, 189, 189)',
    				200: 'rgb(212, 212, 212)',
    				100: 'rgb(230, 230, 230)',
    				50: 'rgb(245, 245, 245)',
    			},
    			white: 'rgb(255, 255, 255)',
    			success: 'rgb(0, 255, 0)',
    			warning: 'rgb(255, 255, 0)',
    			error: 'rgb(255, 0, 0)',

    			// Legacy Support - Mantém compatibilidade (deprecated, use cores semânticas)
    			'lf-blue': 'rgb(0, 164, 223)',
    			'lf-orange': 'rgb(254, 105, 10)',
    			'lf-light-blue': 'rgb(184, 230, 245)',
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
