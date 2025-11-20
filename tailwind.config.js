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
    				DEFAULT: '#EAB849',
    				hover: '#D4A43F',
    				light: '#F8E9B8',
    			},
    			secondary: {
    				DEFAULT: '#00A4DF',
    				hover: '#2EC8FF',
    				light: '#B8E6F5',
    			},
    			accent: {
    				DEFAULT: '#FE690A',
    				hover: '#E55A00',
    				light: '#FF8335',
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
    			warning: '#FFFF00',
    			error: '#FF0000',

    			// Legacy Support - Mantém compatibilidade (deprecated, use cores semânticas)
    			'lf-blue': '#00A4DF',
    			'lf-orange': '#FE690A',
    			'lf-light-blue': '#B8E6F5',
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
