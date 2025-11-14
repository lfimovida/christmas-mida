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
    			'lf-blue': '#00A4DF',
    			'lf-orange': '#FE690A',
    			'lf-orange-light': '#FF8335',
    			'lf-gray': '#ECECEC',
    			'lf-light-gray': '#F2F2F2',
    			'lf-light-blue': '#B8E6F5',
                'lf-blue-soft': '#A5E7FF',
				'lf-blue-hover': '#2EC8FF',
    			'lf-green': '#00FF00',
    			'lf-red': '#FF0000',
    			'lf-yellow': '#FCEE21',
    			'lf-background-blue': '#E1F9FF',
                'lf-black': '#000000',
                'lf-white': '#ffffff'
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
